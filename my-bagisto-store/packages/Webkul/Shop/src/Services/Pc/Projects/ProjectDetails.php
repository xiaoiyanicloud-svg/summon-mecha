<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneProjectService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

final class ProjectDetails
{
    public static function listing(object $market, object $request): array
    {
        return DB::table('project_market_terms as t')->join('scene_projects as p', 'p.id', '=', 't.project_id')
            ->where(['t.market_id' => $market->id, 'p.request_id' => $request->id])->whereColumn('p.quote_id', 't.quote_id')
            ->get(['t.ref', 'p.project_no as display_no', 'p.state as status'])->all();
    }

    public static function resolve(object $market, ?int $owner, string $ref, bool $lock = false): array
    {
        Guard::check(RegionalModules::installed('pc.projects'), 404, 'NOT_FOUND');
        $terms = DB::table('project_market_terms')->where(['market_id' => $market->id, 'ref' => $ref])->first();
        Guard::check($terms && $terms->currency === $market->currency && $terms->exponent === $market->exponent, 404, 'NOT_FOUND');
        $frozen = SceneWorkflow::unpack($terms->snapshot);
        [$scope, $request, $quote] = ProjectScope::quote($market, $frozen['quote_ref'], $owner, $lock);
        Guard::check($quote->id === $terms->quote_id && $terms->terms_hash === $quote->terms_hash
            && $frozen['content_hash'] === $quote->content_hash && $scope->area_id === $terms->area_id
            && $frozen['request_ref'] === $scope->ref, 409, 'STATE_CONFLICT');
        $project = DB::table('scene_projects')->where(['id' => $terms->project_id, 'quote_id' => $quote->id,
            'request_id' => $request->id])->when($lock, fn ($q) => $q->lockForUpdate())->first();
        Guard::check($project !== null, 404, 'NOT_FOUND');

        return [$scope, $project, $terms, $frozen];
    }

    public static function read(object $market, int $owner, string $ref, array $input): array
    {
        Shape::valid(! $input);
        [$scope, $project, $terms, $frozen] = self::resolve($market, $owner, $ref);
        $dto = app(SceneProjectService::class)->detail(new ScenePrincipal($owner, null), $project->id);
        $view = ['ref' => $ref, 'status' => $project->state, 'version' => $project->row_version,
            'display_no' => $project->project_no, 'request_ref' => $scope->ref, 'quote_ref' => $frozen['quote_ref'],
            'area_ref' => DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $terms->area_id])->value('ref'),
            'order_refs' => $frozen['order_refs'], 'allowed_actions' => [], 'tasks' => [], 'acceptances' => [],
            'changes' => [], 'tickets' => [], 'resources' => []]
            + array_intersect_key($dto, array_flip(['returned', 'commercial_state', 'payment_state', 'acceptance_template',
                'schedule', 'resource_attention']));
        foreach ($dto['tasks'] as $task) {
            $view['tasks'][] = ['ref' => CustomerRecords::ref($market, 'scene_task', $task->id), 'name' => $task->name,
                'status' => $task->state, 'occurred_at' => PartnerRules::iso($task->occurred_at)];
        }
        foreach ($dto['resources'] as $resource) {
            $view['resources'][] = array_intersect_key($resource, array_flip(['kind', 'occupies_from', 'occupies_until', 'returned_at']));
        }
        foreach ($dto['acceptances'] as $entry) {
            $view['acceptances'][] = ['key' => $entry->item_key, 'attempt' => $entry->attempt, 'result' => $entry->result,
                'method' => $entry->method, 'occurred_at' => PartnerRules::iso($entry->occurred_at)];
        }
        foreach (['changes' => 'scene_change', 'tickets' => 'scene_ticket'] as $key => $kind) {
            foreach ($dto[$key] as $entry) {
                $view[$key][] = ['ref' => CustomerRecords::ref($market, $kind, $entry->id), 'kind' => $entry->kind,
                    'status' => $entry->state, 'created_at' => PartnerRules::iso($entry->created_at)];
            }
        }

        if (RegionalModules::installed('pc.project_actions')) {
            return ProjectActions::augment($market, $project, $terms, $view);
        }
        return $view;
    }
}
