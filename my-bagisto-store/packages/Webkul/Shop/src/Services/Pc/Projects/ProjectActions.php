<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneProjectService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

final class ProjectActions
{
    private static function pending(object $p): bool
    {
        return DB::table('scene_project_changes')->where('project_id', $p->id)
            ->whereIn('state', ['requested', 'evaluated', 'pending_customer_acceptance'])->exists();
    }

    public static function pendingItems(object $p): array
    {
        $items = [];
        $recorded = DB::table('pc_project_reviews')->where(['project_id' => $p->id, 'kind' => 'rectify'])
            ->pluck('record_id')->all();
        foreach (SceneWorkflow::unpack($p->snapshot)['acceptance_template'] ?? [] as $entry) {
            $last = DB::table('scene_acceptance_records')->where(['project_id' => $p->id, 'item_key' => $entry['key']])
                ->orderByDesc('attempt')->first();
            if ($last?->result === 'pass') {
                continue;
            }
            $items[$entry['key']] = ['required' => $entry['required'] ?? true, 'attempt' => ($last?->attempt ?? 0) + 1,
                'evidence_required' => $entry['evidence_required'] ?? false,
                'ready' => ! $last || in_array($last->id, $recorded, true)];
        }
        return $items;
    }

    public static function augment(object $m, object $p, object $terms, array $view): array
    {
        $view['currency'] = $terms->currency;
        $view['exponent'] = $terms->exponent;
        $view['pending_items'] = self::pendingItems($p);
        $allowed = in_array($m->code, explode(',', (string) getenv('PC_PROJECT_ACTION_MARKETS', true)), true);
        if ($allowed) {
            $view['allowed_actions'][] = 'after_sale';
            if (! in_array($p->state, ['closed', 'cancelled'], true) && ! self::pending($p)) {
                array_push($view['allowed_actions'], 'change', 'cancel');
                if (in_array($p->state, ['awaiting_acceptance', 'rectification'], true)
                    && ! array_filter($view['pending_items'], fn ($x) => ! $x['ready'])) {
                    $view['allowed_actions'][] = 'acceptance';
                }
            }
        }
        $view['changes'] = [];
        foreach (DB::table('scene_project_changes')->where('project_id', $p->id)->orderByDesc('id')->get() as $row) {
            $evaluation = $row->evaluation ? SceneWorkflow::unpack($row->evaluation) : [];
            $delta = $evaluation['schedule_delta'] ?? null;
            $view['changes'][] = ['ref' => CustomerRecords::ref($m, 'scene_change', $row->id),
                'kind' => $row->kind, 'status' => $row->state, 'created_at' => PartnerRules::iso($row->created_at),
                'price_delta_minor' => (string) ($row->price_delta_minor ?? 0),
                'can_decide' => $allowed && $row->state === 'pending_customer_acceptance',
                'summary' => $row->state === 'evaluated' ? null : ($evaluation['summary'] ?? null),
                'schedule' => $delta ? ['starts_at' => PartnerRules::iso($delta['starts_at']),
                    'ends_at' => PartnerRules::iso($delta['ends_at']), 'timezone' => $delta['timezone']] : null];
        }
        $cancel = SceneWorkflow::unpack($p->snapshot)['cancellation_settlement'] ?? null;
        if ($cancel) {
            $view['cancellation'] = ['penalty_minor' => (string) $cancel['penalty_minor'],
                'refund_due_minor' => (string) ($cancel['paid_minor'] - $cancel['penalty_minor'])];
        }
        return $view;
    }

    private static function accept(Request $r, object $m, object $p, string $ref, array $i, ScenePrincipal $owner): array
    {
        Shape::fields($i, ['version', 'items']);
        Shape::valid(is_array($i['items']) && array_is_list($i['items']) && count($i['items']) <= 50);
        Guard::check(! self::pending($p), 409, 'CHANGE_PENDING');
        $remaining = self::pendingItems($p);
        $items = [];
        foreach ($i['items'] as $row) {
            Shape::valid(is_array($row));
            $row += ['note' => null];
            Shape::fields($row, ['key', 'result', 'note', 'evidence_refs']);
            $key = $row['key'];
            Shape::valid(is_string($key) && isset($remaining[$key]) && $remaining[$key]['ready']
                && in_array($row['result'], ['pass', 'fail'], true) && ($row['note'] === null || is_string($row['note']))
                && (! $remaining[$key]['evidence_required'] || ! empty($row['evidence_refs'])));
            $row['evidence_ids'] = ProjectEvidence::attach($r, $m, $p, $ref, 'acceptance', $row['evidence_refs']);
            unset($row['evidence_refs'], $remaining[$key]);
            $items[] = $row;
        }
        Shape::valid(! array_filter($remaining, static fn ($x) => $x['required'] || $x['attempt'] > 1));
        return app(SceneProjectService::class)->acceptance($owner, $p->id, $i['version'], ProjectScope::key($r, $ref),
            ['items' => $items]);
    }

    private static function decide(Request $r, object $m, object $p, string $ref, array $i, ScenePrincipal $owner): array
    {
        $i += ['note' => null];
        Shape::fields($i, ['version', 'change_ref', 'decision', 'note']);
        Shape::valid(Shape::uuid($i['change_ref']) && in_array($i['decision'], ['accept', 'decline'], true));
        $change = ProjectReview::change($m, $p, $i['change_ref']);
        $eval = SceneWorkflow::unpack($change->evaluation);
        if ($i['decision'] === 'accept' && ! empty($eval['schedule_delta'])) {
            Guard::check(! $p->returned && $p->state === 'preparing' && ! DB::table('scene_project_tasks')
                ->where(['project_id' => $p->id, 'state' => 'done'])->exists(), 409, 'SLOT_TAKEN');
        }
        $out = app(SceneProjectService::class)->customerAcceptChange($owner, $p->id, $change->id,
            $i['version'], ProjectScope::key($r, $ref), ['decision' => $i['decision'], 'note' => $i['note']]);
        if ($out['effective'] && ! empty($eval['schedule_delta'])) {
            ProjectReview::rescheduled($m, $p, $eval['schedule_delta']);
        }
        return $out;
    }

    public static function submit(Request $r, string $ref, string $kind, array $i): array
    {
        $m = CustomerRecords::market($r, 'PC_PROJECT_ACTION_MARKETS');
        $user = PcIdentity::current($r);
        Guard::check(RegionalModules::installed('pc.project_actions'), 404, 'NOT_FOUND');
        Shape::valid(is_int($i['version'] ?? null));
        $ack = PcIdentity::once($r, $user, 'pc.project.'.$kind, [$ref, $i], static function () use ($r, $user, $m, $ref, $kind, $i) {
            [, $p] = ProjectDetails::resolve($m, $user->id, $ref, true);
            Guard::check($p->row_version === $i['version'], 409, 'VERSION_CONFLICT');
            $owner = new ScenePrincipal($user->id, null);
            $source = null;
            $proof = [];
            if ($kind === 'acceptance') {
                $out = self::accept($r, $m, $p, $ref, $i, $owner);
                $proof = array_column($i['items'], 'evidence_refs', 'key');
            } elseif ($kind === 'decision') {
                $out = self::decide($r, $m, $p, $ref, $i, $owner);
                $source = $out['id'];
            } else {
                $i += ['evidence_refs' => []];
                Shape::fields($i, ['version', 'action', 'reason', 'evidence_refs']);
                $kind = $i['action'];
                Shape::valid(in_array($kind, ['change', 'cancel', 'after_sale'], true) && is_string($i['reason']) && trim($i['reason']) !== '');
                Guard::check($kind === 'after_sale' ? ! DB::table('scene_service_tickets')
                    ->where(['project_id' => $p->id, 'state' => 'open', 'scope' => 'platform_service'])->exists() : ! self::pending($p),
                    409, 'ACTION_PENDING');
                $proof = $i['evidence_refs'];
                ProjectEvidence::attach($r, $m, $p, $ref, 'project_action', $proof);
                $out = app(SceneProjectService::class)->customerAction($owner, $p->id, $p->row_version,
                    ProjectScope::key($r, $ref), $kind, ['reason' => $i['reason']]);
                $source = $out['id'];
            }
            $id = (string) Str::uuid();
            DB::table('pc_project_actions')->insert(['ref' => $id, 'market_id' => $m->id, 'project_id' => $p->id,
                'customer_id' => $user->id, 'kind' => $kind, 'source_id' => $source, 'base_version' => $p->row_version,
                'evidence' => Shape::encode($proof), 'created_at' => PartnerRules::now()]);
            return ['ref' => $ref, 'action_ref' => $id, 'status' => $out['state'], 'version' => $p->row_version + 1,
                'effective' => $out['effective'] ?? ($kind === 'acceptance')];
        });
        return $kind === 'acceptance' ? $ack + ['project_state' => $ack['status']] : $ack;
    }
}
