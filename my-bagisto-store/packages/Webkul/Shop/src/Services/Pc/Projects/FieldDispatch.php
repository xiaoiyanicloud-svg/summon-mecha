<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketCalendar;
use Webkul\Shop\Services\Market\PartnerCoverage;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\StockSource;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Skills\DeviceRights;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneAssetGuard;
use Webkul\Shop\Services\Scenes\SceneCommercialService;
use Webkul\Shop\Services\Scenes\SceneProjectService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

final class FieldDispatch
{
    public static function history(object $market, string $column, int $id): array
    {
        return DB::table('service_assignments')->where(['market_id' => $market->id, $column => $id])->orderByDesc('revision')
            ->get(['ref', 'status', 'revision', 'starts_at', 'ends_at', 'timezone', 'assignee_ref'])->map(static fn ($a) => [
                'assignment_ref' => $a->ref, 'revision' => $a->revision, 'status' => $a->status, 'assignee_ref' => $a->assignee_ref,
                'starts_at' => PartnerRules::iso($a->starts_at), 'ends_at' => PartnerRules::iso($a->ends_at), 'timezone' => $a->timezone,
            ])->all();
    }

    public static function projects(Request $request, AdminAccess $a, object $market, array $input, ?string $ref): array
    {
        Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['limit', 'cursor']));
        if (! $ref) {
            $q = DB::table('project_market_terms')->where('market_id', $market->id);
            return CustomerRecords::page($request, $q, 'service.projects.'.$a->fingerprint(), $input,
                static function ($terms) use ($market) {
                    [, $p] = ProjectDetails::resolve($market, null, $terms->ref);
                    return ['ref' => $terms->ref, 'display_no' => $p->project_no, 'status' => $p->state, 'version' => $p->row_version];
                }, $market->runtime_region);
        }
        [$s, $p] = ProjectDetails::resolve($market, null, $ref);
        $area = DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $s->area_id])->sole();
        $tasks = [];
        foreach (DB::table('scene_project_tasks')->where('project_id', $p->id)->orderBy('id')->get() as $t) {
            $tasks[] = ['task_ref' => CustomerRecords::ref($market, 'scene_task', $t->id), 'name' => $t->name,
                'status' => $t->state, 'task_version' => $t->row_version, 'task_key' => $t->task_key,
                'dependencies' => SceneWorkflow::unpack($t->dependencies), 'checks' => SceneWorkflow::unpack($t->checklist),
                'assignment_history' => self::history($market, 'task_id', $t->id)];
        }
        return ['ref' => $ref, 'display_no' => $p->project_no, 'status' => $p->state, 'version' => $p->row_version,
            'area_ref' => $area->ref, 'flow' => $s->flow, 'timezone' => $area->timezone, 'tasks' => $tasks];
    }

    private static function target(object $m, string $ref, ?string $task, int $version): array
    {
        $ticket = $p = $t = $model = null;
        if ($task === null) {
            $ticket = DB::table('pc_service_tickets')->where(['market_id' => $m->id, 'ref' => $ref])->lockForUpdate()->first();
            Guard::check($ticket && $ticket->version === $version && in_array($ticket->status, ['open', 'assigned'], true),
                409, 'STATE_CONFLICT');
            $area = $ticket->area_id;
            if ($ticket->project_id) {
                [$scope, $p] = ProjectDetails::resolve($m, $ticket->customer_id, $ticket->subject_ref, true);
                $origin = DB::table('scene_service_tickets')->where(['project_id' => $p->id, 'id' => $ticket->scene_ticket_id])
                    ->lockForUpdate()->first();
                Guard::check($p->id === $ticket->project_id && $scope->area_id === $area && $origin
                    && $origin->state === 'open' && $origin->scope === 'platform_service', 409, 'SERVICE_CLOSED');
            } else {
                [, $claim] = DeviceRights::requireDevice($m, $ticket->customer_id, $ticket->subject_ref);
                Guard::check($claim->id === $ticket->claim_id, 409, 'OWNERSHIP_REVIEW');
                $model = $claim->model_ref;
            }
        } else {
            [$scope, $p] = ProjectDetails::resolve($m, null, $ref, true);
            $area = $scope->area_id;
            $q = DB::table('scene_project_tasks')->where('project_id', $p->id);
            $t = CustomerRecords::locate(clone $q, $m, 'scene_task', $task, true);
            $deps = SceneWorkflow::unpack($t->dependencies);
            Guard::check(in_array($p->state, ['preparing', 'delivering', 'servicing'], true)
                && $t->state !== 'done' && $t->row_version === $version
                && $q->whereIn('task_key', $deps)->where('state', 'done')->lockForUpdate()->get()->count() === count($deps),
                409, 'TASK_BLOCKED');
        }
        return compact('ticket', 'p', 't', 'area', 'model', 'ref', 'task');
    }

    private static function validate(AdminAccess $a, object $m, array $target, array $plan, bool $complete): array
    {
        Shape::fields($plan, ['capability_ref', 'partner_ref', 'assignee_ref', 'starts_at', 'ends_at']);
        foreach (['capability_ref', 'partner_ref', 'assignee_ref'] as $field) {
            Shape::valid(Shape::uuid($plan[$field]));
        }
        $start = PartnerRules::date($plan['starts_at']);
        $end = PartnerRules::date($plan['ends_at']);
        $now = PartnerRules::now();
        $key = $target['task'] ?? $target['ref'];
        $rule = json_decode((string) getenv('PC_SERVICE_PLANS', true), true, 12)[$m->code][$key] ?? null;
        Guard::check($start < $end && ($complete ? $start <= $now : $now <= $start)
            && is_array($rule) && ($rule['region'] ?? null) === $m->runtime_region && ($rule['ref'] ?? '') === $target['ref']
            && ($rule['task_ref'] ?? null) === $target['task'] && Shape::uuid($rule['approval_ref'] ?? null)
            && Shape::uuid($rule['model_ref'] ?? null) && Shape::uuid($rule['area_ref'] ?? null)
            && (! $target['model'] || $target['model'] === $rule['model_ref'])
            && ($rule['capability_ref'] ?? null) === $plan['capability_ref']
            && PartnerRules::date($rule['from'] ?? null) <= $start && PartnerRules::date($rule['until'] ?? null) >= $end
            && PartnerRules::date($rule['valid_until'] ?? null) > max($now, $end)
            && $a->installation->partnerPermission($m->code, 'read'), 409, 'SERVICE_UNAVAILABLE');
        $area = PartnerRules::area($m->id, $rule['area_ref'], 'onsite');
        $cap = DB::table('partner_capabilities')->where(['market_id' => $m->id, 'ref' => $plan['capability_ref']])
            ->lockForUpdate()->first();
        $partner = DB::table(PartnerRules::table($a->installation))->where(['market_id' => $m->id, 'ref' => $plan['partner_ref']])
            ->sharedLock()->first();
        Guard::check($area->id === $target['area'] && $cap && $partner && in_array($rule['flow'] ?? null, ['support', 'develop', 'rent'], true)
            && ($target['task'] !== null || $rule['flow'] === 'support'), 409, 'CAPABILITY_INACTIVE');
        $facts = PartnerCoverage::confirm($m, $partner, $cap, ['area_ref' => $area->ref, 'mode' => 'onsite',
            'flow' => $rule['flow'], 'scope_key' => $rule['model_ref'], 'units' => 1]);
        $limits = json_decode($cap->limits, true, 5, JSON_THROW_ON_ERROR);
        Guard::check($end <= PartnerRules::date($facts['valid_to']) && in_array($plan['assignee_ref'], $limits['staff_refs'], true),
            409, 'STAFF_UNAVAILABLE');
        self::resources($m, $target, $plan, $start, $end, $area);
        return [$cap, $area, $start, $end, $facts['max_units'], Shape::digest($rule)];
    }

    private static function resources(object $m, array $target, array $plan, string $start, string $end, object $area): void
    {
        $p = $target['p'];
        $items = $target['t'] ? SceneWorkflow::unpack($p->snapshot)['resources'] ?? [] : [];
        $operators = [];
        foreach ($items as $item) {
            $id = $item['resource']['resource_id'];
            $slot = DB::table('scene_reservations')->where(['quote_id' => $p->quote_id, 'resource_id' => $id,
                'state' => 'confirmed'])->whereNull('returned_at')->lockForUpdate()->first();
            $link = DB::table('market_resource_links')->where(['market_id' => $m->id, 'resource_id' => $id])->sharedLock()->first();
            $r = DB::table('scene_resources')->where('id', $id)->lockForUpdate()->first();
            Guard::check($slot && $link && $r && $r->identity_hash === $link->identity_hash && $r->state === 'ready'
                && $slot->occupies_from <= $start && $slot->occupies_until >= $end && $r->verification_expires_at >= $end
                && $r->city === $area->city_code && $r->timezone === $area->timezone, 409, 'RESOURCE_UNVERIFIED');
            $source = DB::table('market_supply_sources')->where(['market_id' => $m->id, 'id' => $link->source_id])->sharedLock()->sole();
            [$manifest, , $members] = MarketCalendar::members($m, $source);
            Guard::check($manifest['area_ref'] === $area->ref && $manifest['valid_until'] >= $end && isset($members[$link->ref])
                && $r->row_version === $members[$link->ref]['revision']
                && ! StockSource::policy($m, MarketCalendar::key($source, $link))['paused'], 409, 'RESOURCE_UNVERIFIED');
            if ($r->kind === 'robot') {
                app(SceneAssetGuard::class)->forScene((int) $r->binding_id);
            } elseif ($r->kind === 'operator') {
                $operators[] = $members[$link->ref]['role_ref'];
            }
        }
        Guard::check(! $operators || in_array($plan['assignee_ref'], $operators, true), 409, 'STAFF_UNAVAILABLE');
    }

    public static function assign(AdminAccess $a, object $m, string $ref, ?string $task, array $i): array
    {
        $i += ['replaces' => null];
        Shape::fields($i, ['version', 'partner_ref', 'capability_ref', 'assignee_ref', 'starts_at', 'ends_at', 'replaces']);
        Shape::valid(is_int($i['version']) && ($i['replaces'] === null || Shape::uuid($i['replaces'])));
        $target = self::target($m, $ref, $task, $i['version']);
        $t = $target['t'];
        $ticket = $target['ticket'];
        $q = DB::table('service_assignments')->where('market_id', $m->id)
            ->where($task ? 'task_id' : 'ticket_id', $t?->id ?? $ticket->id)->orderByDesc('revision')->lockForUpdate();
        $last = $q->first();
        $active = $last?->active_key ? $last : null;
        Guard::check($active?->ref === $i['replaces'] && (! $active || $active->status === 'assigned'), 409, 'STATE_CONFLICT');
        $plan = array_diff_key($i, ['replaces' => 1, 'version' => 1]);
        [$cap, $area, $start, $end, $max, $approval] = self::validate($a, $m, $target, $plan, false);
        $now = PartnerRules::now();
        // 同一人员在本区跨市场排班共用一行锁，能力的并发上限由能力行锁串行化。
        $staff = ['staff_ref' => $plan['assignee_ref']];
        DB::table('pc_service_staff')->insertOrIgnore($staff + ['created_at' => $now]);
        DB::table('pc_service_staff')->where($staff)->lockForUpdate()->sole();
        $overlap = DB::table('service_assignments')->whereNotNull('active_key')
            ->when($active, fn ($q) => $q->where('id', '!=', $active->id))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->lockForUpdate();
        Guard::check(! (clone $overlap)->where('assignee_ref', $plan['assignee_ref'])->first()
            && (clone $overlap)->where('capability_id', $cap->id)->limit($max)->get()->count() < $max,
            409, 'SLOT_TAKEN');
        if ($active) {
            DB::table('service_assignments')->where('id', $active->id)->update([
                'active_key' => null, 'status' => 'reassigned', 'updated_at' => $now]);
        }
        $id = (string) Str::uuid();
        $revision = ($last?->revision ?? 0) + 1;
        DB::table('service_assignments')->insert(['ref' => $id, 'market_id' => $m->id, 'project_id' => $target['p']?->id,
            'task_id' => $t?->id, 'ticket_id' => $ticket?->id, 'capability_id' => $cap->id, 'assignee_ref' => $plan['assignee_ref'],
            'starts_at' => $start, 'ends_at' => $end, 'timezone' => $area->timezone, 'status' => 'assigned',
            'active_key' => Shape::digest([$m->id, $ref, $task]), 'revision' => $revision,
            'plan' => Shape::encode(['data' => $plan, 'approval' => $approval]), 'created_by' => $a->subject,
            'created_at' => $now, 'updated_at' => $now]);
        if ($ticket) {
            DB::table('pc_service_tickets')->where('id', $ticket->id)->update(['status' => 'assigned',
                'version' => $ticket->version + 1, 'updated_at' => $now]);
        }
        return ['ref' => $ref, 'assignment_ref' => $id, 'status' => 'assigned', 'revision' => $revision,
            'version' => $ticket ? $ticket->version + 1 : $t->row_version];
    }

    private static function proof(object $m, array $target, object $row, array $input): array
    {
        $config = json_decode((string) getenv('PC_SERVICE_EVIDENCE', true), true, 14)[$m->code] ?? [];
        $ids = $hashes = [];
        $occurred = null;
        foreach ($input['evidence_refs'] as $ref) {
            Shape::valid(Shape::uuid($ref) && ! isset($hashes[$ref]));
            $pin = $config[$ref] ?? null;
            Guard::check(is_array($pin) && ($pin['region'] ?? '') === $m->runtime_region && ($pin['ref'] ?? '') === $target['ref']
                && ($pin['task_ref'] ?? null) === $target['task'] && ($pin['assignment_ref'] ?? null) === $row->ref
                && ($pin['assignee_ref'] ?? '') === $row->assignee_ref && ($pin['checks'] ?? []) === $input['checks']
                && is_string($pin['occurred_at'] ?? null) && PartnerRules::date($pin['valid_until'] ?? null) > PartnerRules::now(),
                409, 'EVIDENCE_INVALID');
            $occurred ??= $pin['occurred_at'];
            $date = PartnerRules::date($occurred);
            Guard::check($pin['occurred_at'] === $occurred && $date >= substr($row->starts_at, 0, 19)
                && $date <= substr($row->ends_at, 0, 19) && $date <= PartnerRules::now(), 409, 'EVIDENCE_INVALID');
            if ($target['p']) {
                Shape::valid(is_int($pin['attachment_id'] ?? null) && ! in_array($pin['attachment_id'], $ids, true));
                $proof = app(SceneCommercialService::class)->evidence($target['p']->request_id, [$pin['attachment_id']]);
                $ids[] = $pin['attachment_id'];
                $digest = $proof[0]['sha256'];
            } else {
                $digest = Shape::digest(['ticket' => $target['ref'], 'assignment' => $row->ref, 'staff' => $row->assignee_ref,
                    'occurred_at' => $occurred, 'checks' => $input['checks'], 'resolution' => $input['note']]);
            }
            Guard::check(($pin['sha256'] ?? '') === $digest, 409, 'EVIDENCE_INVALID');
            $hashes[$ref] = $digest;
        }
        return [$ids, $occurred, $hashes];
    }

    public static function complete(AdminAccess $a, object $m, string $ref, ?string $task, array $i): array
    {
        $i += ['note' => ''];
        Shape::fields($i, ['version', 'assignment_ref', 'checks', 'evidence_refs', 'note']);
        Shape::valid(is_int($i['version']) && Shape::uuid($i['assignment_ref']) && is_array($i['checks'])
            && array_is_list($i['checks']) && $i['checks'] && count($i['checks']) <= 30
            && is_array($i['evidence_refs']) && array_is_list($i['evidence_refs']) && $i['evidence_refs']
            && count($i['evidence_refs']) <= 12 && is_string($i['note']) && mb_strlen($i['note']) <= 2000
            && ($task || trim($i['note']) !== ''));
        foreach ($i['checks'] as $check) {
            Shape::valid(is_string($check) && trim($check) !== '' && mb_strlen($check) <= 80);
        }
        Shape::valid(count(array_unique($i['checks'])) === count($i['checks']));
        $target = self::target($m, $ref, $task, $i['version']);
        $row = DB::table('service_assignments')->where(['market_id' => $m->id, 'ref' => $i['assignment_ref'],
            'task_id' => $target['t']?->id, 'project_id' => $target['p']?->id, 'ticket_id' => $target['ticket']?->id,
            'active_key' => Shape::digest([$m->id, $ref, $task]), 'status' => 'assigned'])->lockForUpdate()->first();
        Guard::check($row !== null, 409, 'ASSIGNMENT_CHANGED');
        $plan = json_decode($row->plan, true, 8, JSON_THROW_ON_ERROR);
        [$cap, $area, $start, $end, , $approval] = self::validate($a, $m, $target, $plan['data'], true);
        Guard::check($row->capability_id === $cap->id && $row->timezone === $area->timezone
            && $row->assignee_ref === $plan['data']['assignee_ref'] && $start === substr($row->starts_at, 0, 19)
            && $end === substr($row->ends_at, 0, 19) && $plan['approval'] === $approval, 409, 'ASSIGNMENT_CHANGED');
        [$ids, $occurred, $hashes] = self::proof($m, $target, $row, $i);
        $service = app(SceneProjectService::class);
        if ($task) {
            $result = $service->completeTask($target['p']->id, $target['t']->id, $i['version'],
                ['checks' => $i['checks'], 'evidence_ids' => $ids, 'occurred_at' => $occurred], $a->adminId);
            $ack = ['status' => $result['state'], 'project_status' => $result['project_state'], 'version' => $result['row_version']];
        } else {
            $t = $target['ticket'];
            if ($t->scene_ticket_id) {
                $scene = DB::table('scene_service_tickets')->where('id', $t->scene_ticket_id)->lockForUpdate()->sole();
                $service->resolveTicket($scene->id, $scene->row_version, $i['note'], $a->adminId);
            }
            $ack = ['status' => 'resolved', 'version' => $t->version + 1];
            DB::table('pc_service_tickets')->where('id', $t->id)->update($ack + ['resolution' => $i['note'], 'updated_at' => PartnerRules::now()]);
        }
        DB::table('service_assignments')->where('id', $row->id)->update(['active_key' => null, 'status' => 'done',
            'evidence' => Shape::encode(['proofs' => $hashes, 'occurred_at' => $occurred, 'checks' => $i['checks'],
                'note' => $i['note'], 'completed_by' => $a->subject]), 'updated_at' => PartnerRules::now()]);
        return $ack + ['ref' => $ref, 'assignment_ref' => $row->ref];
    }
}
