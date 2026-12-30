<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Pc\Skills\DeviceRights;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneProjectService;

final class ServiceTickets
{
    public static function create(Request $request, array $input): array
    {
        $market = CustomerRecords::market($request, 'PC_SERVICE_MARKETS');
        $customer = PcIdentity::current($request);
        Guard::check(RegionalModules::installed('pc.services')
            && in_array($market->code, explode(',', (string) getenv('PC_SERVICE_INTAKE_MARKETS', true)), true), 503, 'FEATURE_DISABLED');
        $project = isset($input['project_ref']);
        $key = $project ? 'project_ref' : 'device_ref';
        $input += ['evidence_refs' => [], 'requested_time' => null];
        Shape::fields($input, ['purpose', $key, 'area_ref', 'description', 'requested_time', 'evidence_refs']);
        Shape::valid(Shape::uuid($input[$key]) && Shape::uuid($input['area_ref'])
            && ($project ? $input['purpose'] === 'project_service' : in_array($input['purpose'], ['inspection', 'repair', 'maintenance'], true))
            && is_string($input['description']) && trim($input['description']) !== '' && mb_strlen($input['description']) <= 3000
            && is_array($input['evidence_refs']) && array_is_list($input['evidence_refs']) && count($input['evidence_refs']) <= 8);
        $when = $input['requested_time'] === null ? null : PartnerRules::date($input['requested_time']);
        return PcIdentity::once($request, $customer, 'service.ticket.create', $input,
            static function () use ($customer, $market, $request, $key, $input, $project, $when) {
                $now = PartnerRules::now();
                Shape::valid($when === null || $when > $now);
                $owner = $customer->id;
                $area = PartnerRules::area($market->id, $input['area_ref'], 'onsite');
                $subject = $input[$key];
                $scene = $p = $claim = null;
                if ($project) {
                    [$scope, $p] = ProjectDetails::resolve($market, $owner, $subject, true);
                    Guard::check($scope->area_id === $area->id, 409, 'AREA_MISMATCH');
                } else {
                    [, $claim] = DeviceRights::requireDevice($market, $owner, $subject);
                }
                $refs = [];
                foreach ($input['evidence_refs'] as $proof) {
                    Shape::valid(Shape::uuid($proof) && ! in_array($proof, $refs, true));
                    PrivateProof::checked($request, $proof, $project ? 'project_service' : 'device_service', $subject);
                    $refs[] = $proof;
                }
                if ($project) {
                    $scene = app(SceneProjectService::class)->customerAction(new ScenePrincipal($owner, null),
                        $p->id, $p->row_version, ProjectScope::key($request, $subject), 'after_sale',
                        ['reason' => $input['description'], 'scope' => 'platform_service']);
                }
                $ref = (string) Str::uuid();
                DB::table('pc_service_tickets')->insert(['ref' => $ref, 'market_id' => $market->id, 'customer_id' => $owner,
                    'project_id' => $p?->id, 'scene_ticket_id' => $scene['id'] ?? null, 'claim_id' => $claim?->id,
                    'purpose' => $input['purpose'], 'subject_ref' => $subject, 'area_id' => $area->id,
                    'description' => $input['description'], 'requested_time' => $when, 'evidence' => Shape::encode($refs),
                    'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);
                return ['ticket_ref' => $ref, 'status' => 'open'];
            });
    }

    public static function view(object $market, object $t, bool $private): array
    {
        $a = DB::table('service_assignments')->where(['market_id' => $market->id, 'ticket_id' => $t->id])
            ->whereNotNull('active_key')->first();
        $area = DB::table('service_areas')->where(['id' => $t->area_id, 'market_id' => $market->id])->first();
        Guard::check($area !== null, 404, 'NOT_FOUND');
        $scene = $t->scene_ticket_id ? DB::table('scene_service_tickets')->where(['id' => $t->scene_ticket_id,
            'project_id' => $t->project_id])->first() : null;
        $resolved = $scene?->state === 'resolved';
        return ['ref' => $t->ref, 'ticket_ref' => $t->ref, 'purpose' => $t->purpose, 'version' => $t->version,
            'status' => $resolved ? $scene->state : $t->status, 'area_ref' => $area->ref, 'timezone' => $area->timezone,
            'requested_time' => PartnerRules::iso($t->requested_time), 'starts_at' => PartnerRules::iso($a?->starts_at),
            'ends_at' => PartnerRules::iso($a?->ends_at), 'opened_at' => PartnerRules::iso($t->created_at)]
            + ($private ? ['description' => $t->description, 'resolution' => $t->resolution,
                $t->project_id ? 'project_ref' : 'device_ref' => $t->subject_ref,
                'attachment_count' => count(json_decode($t->evidence, true, 5, JSON_THROW_ON_ERROR))] : []);
    }

    public static function read(Request $request, ?string $ref, array $input, ?AdminAccess $actor = null, ?object $market = null): array
    {
        $market ??= CustomerRecords::market($request, 'PC_SERVICE_MARKETS');
        Guard::check(RegionalModules::installed('pc.services'), 404, 'NOT_FOUND');
        Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['limit', 'cursor']));
        $q = DB::table('pc_service_tickets')->where('market_id', $market->id);
        if (! $actor) {
            $user = PcIdentity::current($request);
            $q->where('customer_id', $user->id);
        }
        if ($ref) {
            $t = $q->where('ref', $ref)->first();
            Guard::check($t && $t->ref === $ref, 404, 'NOT_FOUND');
            $private = ! $actor || BusinessScope::visible($actor, $market->code, 'service.detail', 'PC_SERVICE_PRIVATE_MARKETS');
            $dto = self::view($market, $t, $private);
            if ($actor) {
                $dto['assignment_history'] = FieldDispatch::history($market, 'ticket_id', $t->id);
            }
            return $dto;
        }
        $who = $actor ? $actor->fingerprint() : $user->id;
        return CustomerRecords::page($request, $q, 'service.tickets.'.$who, $input,
            static fn ($t) => self::view($market, $t, false), $actor ? $market->runtime_region : null);
    }
}
