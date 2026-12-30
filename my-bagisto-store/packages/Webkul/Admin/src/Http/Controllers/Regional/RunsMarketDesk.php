<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

trait RunsMarketDesk
{
    use RunsRegionalOperation;

    private function inspect(Request $request, string $action, callable $read, ?string $ref = null): JsonResponse
    {
        return $this->run($request, $action, 'GET', fn ($session) => DB::transaction(static function () use ($session, $request, $action, $read, $ref) {
            $actor = $session->locked();
            $market = BusinessScope::market($actor, $request, $action, static::READ_MARKETS);
            Guard::check(RegionalModules::installed(static::MODULE), 503, 'FEATURE_DISABLED');
            $data = $read($actor, $market, $request->query->all());
            if ($ref) {
                AdminAudit::append($actor->subject, $market->code, $action, static::RESOURCE, $ref,
                    'allowed', null, $request->attributes->get('pc.request_id'), ['region' => $actor->installation->region]);
            }

            return $data;
        }, 3));
    }

    private function modify(Request $request, string $action, ?string $ref, callable $write,
        string $method = 'POST', int $status = 200, ?string $switch = null): JsonResponse
    {
        return $this->run($request, $action, $method, static function ($actor, $input) use ($request, $action, $ref, $write, $switch) {
            $market = BusinessScope::market($actor, $request, $action, $switch ?? static::WRITE_MARKETS);
            Guard::check(RegionalModules::installed(static::MODULE)
                && BusinessScope::visible($actor, $market->code, static::READ_ACTION, static::READ_MARKETS), 403, 'FEATURE_DISABLED');

            return RegionalCommand::once($request, ['desk', $actor->installation->region, $actor->subject, $market->code],
                $action, $request->route('task') ? [$ref, $request->route('task'), $input] : [$ref, $input], static function () use ($actor, $market, $action, $ref, $write, $input, $request) {
                    $ack = $write($actor, $market, $input);
                    AdminAudit::append($actor->subject, $market->code, $action, static::RESOURCE, $ref ?? ($ack['ref'] ?? null),
                        'allowed', null, $request->attributes->get('pc.request_id'), ['region' => $actor->installation->region]);

                    return $ack;
                });
        }, $status);
    }
}
