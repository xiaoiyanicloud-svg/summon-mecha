<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Webkul\Shop\Services\Pc\International\GatewayInbox;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionAdmission;
use Webkul\Shop\Services\Region\RegionalFailure;
use Webkul\Shop\Services\Region\RegionRuntime;

// 专用 H 入口。禁止作为 PC 会话接口的通配代理，不经过 JSON 重写或表单解析。
define('LARAVEL_START', microtime(true));
require __DIR__.'/../vendor/autoload.php';

$status = 404;
$permit = null;
try {
    $request = Request::capture();
    $host = (string) getenv('PC_GATEWAY_HOST', true);
    if (getenv('PC_REGION_ENABLED', true) !== 'true' || getenv('PC_PAYMENT_HOOK', true) !== 'true'
        || $request->getRealMethod() !== 'POST' || $request->server->get('HTTP_HOST') !== $host
        || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || $request->headers->get('Content-Type') !== 'application/json'
        || ! preg_match('~^/payment-hooks/v1/(sandbox)/([0-9a-f-]{36})$~D', $request->getRequestUri(), $matches)) {
        throw new RegionalFailure(404, 'NOT_FOUND');
    }
    foreach (['cookie', 'origin', 'authorization', 'x-region', 'x-http-method-override', 'content-encoding',
        'forwarded', 'x-forwarded-host', 'x-forwarded-for', 'x-forwarded-proto'] as $field) {
        RegionalFailure::check(! $request->headers->has($field));
    }
    $headers = [];
    foreach (['time', 'nonce', 'signature'] as $field) {
        $values = $request->headers->all('x-settlement-'.$field);
        RegionalFailure::check(count($values) === 1);
        $headers[$field] = $values[0];
    }
    $raw = $request->getContent();
    RegionalFailure::check(strlen($raw) <= 16384 && $raw !== '', 413, 'INVALID_REQUEST');
    $deployment = Deployment::fromProcess();
    RegionalFailure::check($deployment->value('region') === 'INTL' && $deployment->value('environment') === 'testing'
        && ! in_array($host, [$deployment->customerHost(), $deployment->value('ops_host')], true));
    $permit = RegionAdmission::acquire($deployment, false);
    RegionalFailure::check($permit !== null, 429, 'RATE_LIMITED');
    $app = require __DIR__.'/app.php';
    $app->instance(Deployment::class, $deployment);
    $app->instance('request', $request);
    $runtime = RegionRuntime::attach($app, $deployment, 'http');
    $app->make(Kernel::class)->bootstrap();
    $runtime->run(static fn () => GatewayInbox::accept($matches[1], $matches[2], $raw, $headers));
    $status = 200;
} catch (RegionalFailure $e) {
    $status = $e->status;
} catch (Throwable) {
    $status = 503;
} finally {
    $permit?->release();
}
(new Response($status === 200 ? 'ACK' : 'RETRY', $status,
    ['Cache-Control' => 'no-store', 'Content-Type' => 'text/plain; charset=utf-8']))->send();
