<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class AdvisorTools
{
    public const TOOLS = ['technical.read', 'business.read', 'supply.lookup', 'order.status', 'model.extract'];

    public static function grants(object $market, string $role, string $flow): array
    {
        $settings = RegionalAdvisor::policy($market);
        if (! $settings || ! RegionalModules::installed('advisor.tools')) {
            return [];
        }
        $rows = DB::table('advisor_tool_policies')->where(['market_id' => $market->id, 'role_key' => $role, 'allowed' => true])
            ->where('expires_at', '>', PartnerRules::now())->orderBy('id')->sharedLock()->get();
        $permitted = [];
        foreach ($rows as $row) {
            $name = $row->tool.'.'.$row->action;
            if (! in_array($name, self::TOOLS, true) || ($role !== 'customer' && $name === 'order.status')) {
                continue;
            }
            $scope = json_decode($row->scope, true, 8, JSON_THROW_ON_ERROR);
            if (($scope['market_code'] ?? '') !== $market->code || ! in_array($flow, $scope['flows'] ?? [], true)) {
                continue;
            }
            $on = match ($name) {
                'technical.read', 'business.read' => ($settings['knowledge'][$row->tool] ?? false) === true,
                'model.extract' => ($settings['model'] ?? false) === true,
                default => ($settings['business_tools'] ?? false) === true,
            };
            if ($on) {
                $permitted[$name] = (int) $row->policy_version;
            }
        }

        return $permitted;
    }

    public static function order(Request $request, object $session, array $grants, mixed $command): array
    {
        Shape::fields($command, ['action', 'object_ref']);
        Guard::check($session->customer_id && $command['action'] === 'order.status' && isset($grants['order.status'])
            && Shape::uuid($command['object_ref']), 403, 'TOOL_DENIED');
        $local = CustomerRecords::market($request);
        Guard::check($local->id === $session->market_id);
        $row = CustomerRecords::locate(CustomerRecords::owned($local, $session->customer_id, 'orders'),
            $local, 'orders', $command['object_ref']);

        return ['ref' => $command['object_ref'], 'status' => $row->status];
    }
}
