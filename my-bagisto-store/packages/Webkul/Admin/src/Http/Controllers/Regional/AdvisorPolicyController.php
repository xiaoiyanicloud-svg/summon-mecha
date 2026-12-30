<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Ai\Regional\AdvisorQuestions;
use Webkul\Shop\Services\Ai\Regional\AdvisorTools;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AdvisorPolicyController
{
    use RunsMarketDesk;

    private const MODULE = 'advisor.tools';
    private const RESOURCE = 'advisor_policy';
    private const READ_MARKETS = 'PC_ADVISOR_POLICY_MARKETS';
    private const WRITE_MARKETS = 'PC_ADVISOR_GRANT_MARKETS';
    private const READ_ACTION = 'advisor.policy';

    public function read(Request $request): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static function ($actor, $market, $input) use ($request) {
            Shape::valid(! array_diff(array_keys($input), ['cursor', 'limit', 'role']));
            $query = DB::table('advisor_tool_policies')->where('market_id', $market->id);
            if (isset($input['role'])) {
                Shape::valid(in_array($input['role'], ['guest', 'customer'], true));
                $query->where('role_key', $input['role']);
            }

            return CustomerRecords::page($request, $query, 'advisor.policies.'.$actor->fingerprint(), $input, static fn ($row) => [
                'ref' => $row->ref, 'role' => $row->role_key, 'action' => $row->tool.'.'.$row->action, 'enabled' => (bool) $row->allowed,
                'scope' => json_decode($row->scope, true, 8, JSON_THROW_ON_ERROR), 'version' => $row->policy_version,
                'expires_at' => $row->expires_at, 'reason' => $row->reason,
            ], $actor->installation->region);
        });
    }

    public function save(Request $request, ?string $ref = null): JsonResponse
    {
        $enable = $request->json('enabled') === true;

        return $this->modify($request, 'advisor.policy', $ref, static function ($actor, $market, $input) use ($ref) {
            Shape::fields($input, ['role', 'action', 'scope', 'enabled', 'version', 'reason']);
            $scope = $input['scope'];
            $role = $input['role'];
            Shape::valid(is_bool($input['enabled']) && in_array($role, ['guest', 'customer'], true)
                && in_array($input['action'], AdvisorTools::TOOLS, true)
                && ($role === 'customer' || $input['action'] !== 'order.status') && is_int($input['version']));
            Shape::fields($scope, ['flows', 'expires_at']);
            Shape::valid(is_array($scope['flows']) && array_is_list($scope['flows']) && $scope['flows']
                && count($scope['flows']) <= count(AdvisorQuestions::ORDER));
            foreach ($scope['flows'] as $flow) {
                Shape::valid(is_string($flow) && isset(AdvisorQuestions::ORDER[$flow]));
            }
            $reason = InquiryDesk::plain($input['reason'], 160);
            $expires = PartnerRules::date($scope['expires_at']);
            Guard::check(! $input['enabled'] || ($ref && $market->status === 'published' && $expires > PartnerRules::now()),
                409, 'EVIDENCE_INACTIVE');
            [$tool, $action] = explode('.', $input['action']);
            $where = ['market_id' => $market->id, 'role_key' => $role, 'tool' => $tool, 'action' => $action];
            DB::table('business_markets')->where('id', $market->id)->lockForUpdate()->first();
            $old = DB::table('advisor_tool_policies')->where($where)->lockForUpdate()->first();
            Guard::check($ref ? ($old && $old->ref === $ref && $old->policy_version === $input['version'])
                : (! $old && $input['version'] === 0 && ! $input['enabled']), 409, 'VERSION_CONFLICT');
            $ref ??= (string) Str::uuid();
            $version = $input['version'] + 1;
            $values = ['ref' => $ref, 'scope' => Shape::encode(['market_code' => $market->code] + $scope),
                'allowed' => $input['enabled'], 'expires_at' => $expires, 'updated_at' => now('UTC'),
                'policy_version' => $version, 'reason' => $reason, 'author_ref' => $actor->subject];
            if ($old) {
                DB::table('advisor_tool_policies')->where('id', $old->id)->update($values);
            } else {
                DB::table('advisor_tool_policies')->insert($where + $values + ['created_at' => now('UTC')]);
            }
            DB::table('advisor_policy_history')->insert(['policy_ref' => $ref, 'policy_version' => $version, 'market_id' => $market->id,
                'scope' => $values['scope'], 'allowed' => $values['allowed'], 'actor_ref' => $actor->subject,
                'reason' => $reason, 'occurred_at' => now('UTC')]);

            return ['ref' => $ref, 'version' => $version, 'enabled' => $values['allowed']];
        }, $ref ? 'PUT' : 'POST', $ref ? 200 : 201, $enable ? self::WRITE_MARKETS : self::READ_MARKETS);
    }
}
