<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionAdmission;
use Webkul\Shop\Services\Region\RegionalDatabase;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 区域后台专用进程。登录前同样验证本区连接。只放行已登记的方法、路径和路由名。 */
final class AdminHttp
{
    private const ROUTES = [
        'GET login' => 'login',
        'POST login' => 'authenticate',
        'POST logout' => 'logout',
        'GET dashboard' => 'home',
        'GET regional/v1/contexts' => 'contexts',
        'GET regional/v1/markets' => 'markets',
        'PUT regional/v1/markets/{ref}/features' => 'markets.update',
        'GET regional/v1/grants' => 'grants.index',
        'PUT regional/v1/grants/{ref}' => 'grants.update',
        'POST regional/v1/switch' => 'switch',
        'POST regional/v1/switch/accept' => 'switch.accept',
        'POST regional/v1/audits/exports' => 'exports.create',
        'GET regional/v1/audits/exports/{ref}' => 'exports.status',
        'GET regional/v1/audits/exports/{ref}/file' => 'exports.file',
        'GET regional/v1/masters' => 'masters.index',
        'GET regional/v1/masters/{ref}' => 'masters.show',
        'POST regional/v1/masters/{ref}/publish' => 'masters.publish',
        'POST regional/v1/masters/{ref}/withdraw' => 'masters.withdraw',
        'GET regional/v1/partners' => 'partners.index',
        'GET regional/v1/partners/{ref}' => 'partners.show',
        'POST regional/v1/partners' => 'partners.create',
        'POST regional/v1/partners/{ref}/review' => 'partners.review',
        'PUT regional/v1/partners/{ref}/capabilities' => 'partners.capability',
        'GET regional/v1/listings' => 'listings.index',
        'POST regional/v1/listings' => 'listings.create',
        'POST regional/v1/listings/{ref}/publish' => 'listings.publish',
        'POST regional/v1/listings/{ref}/withdraw' => 'listings.withdraw',
        'GET regional/v1/offers' => 'offers.index',
        'POST regional/v1/offers' => 'offers.create',
        'POST regional/v1/offers/{ref}/prices' => 'offers.prices',
        'GET regional/v1/resources' => 'resources.index',
        'POST regional/v1/resources/{ref}/pause' => 'resources.pause',
        'GET regional/v1/customers' => 'customers.index',
        'GET regional/v1/customers/{ref}' => 'customers.show',
        'GET regional/v1/inquiries' => 'inquiries.index',
        'GET regional/v1/inquiries/{ref}' => 'inquiries.show',
        'POST regional/v1/inquiries/{ref}/followups' => 'inquiries.follow',
        'GET regional/v1/partner-applications' => 'cooperations.index',
        'GET regional/v1/partner-applications/{ref}' => 'cooperations.show',
        'POST regional/v1/partner-applications/{ref}/review' => 'cooperations.review',
        'GET regional/v1/advisor/knowledge' => 'advisor.knowledge',
        'GET regional/v1/advisor/knowledge/{ref}' => 'advisor.knowledge.show',
        'POST regional/v1/advisor/knowledge/drafts' => 'advisor.draft',
        'POST regional/v1/advisor/knowledge/publish' => 'advisor.publish',
        'POST regional/v1/advisor/knowledge/{ref}/withdraw' => 'advisor.withdraw',
        'POST regional/v1/advisor/knowledge/{ref}/reindex' => 'advisor.reindex',
        'GET regional/v1/advisor/tools' => 'advisor.tools',
        'POST regional/v1/advisor/tools' => 'advisor.tools.create',
        'PUT regional/v1/advisor/tools/{ref}' => 'advisor.tools.update',
        'GET regional/v1/orders' => 'orders.index',
        'GET regional/v1/orders/{ref}' => 'orders.show',
        'GET regional/v1/payment-accounts' => 'finance.accounts',
        'POST regional/v1/payment-accounts' => 'finance.enroll',
        'POST regional/v1/payment-accounts/{ref}/review' => 'finance.confirm',
        'GET regional/v1/payments' => 'finance.payments',
        'POST regional/v1/payments/{ref}/record' => 'finance.record',
        'POST regional/v1/payments/{ref}/review' => 'finance.review',
        'GET regional/v1/reconciliation' => 'finance.cases',
        'POST regional/v1/reconciliation/{ref}/resolve' => 'finance.resolve',
        'GET regional/v1/order-claims' => 'refunds.claims',
        'POST regional/v1/order-claims/{ref}/review' => 'refunds.decision',
        'POST regional/v1/payments/{ref}/bank-return' => 'refunds.bank',
        'POST regional/v1/orders/{ref}/refunds' => 'refunds.store',
        'GET regional/v1/fulfillments' => 'fulfillments.index',
        'GET regional/v1/fulfillments/{ref}' => 'fulfillments.show',
        'POST regional/v1/fulfillments/{ref}/assign' => 'fulfillments.assign',
        'POST regional/v1/fulfillments/{ref}/ship' => 'fulfillments.ship',
        'POST regional/v1/fulfillments/{ref}/handover' => 'fulfillments.handover',
        'POST regional/v1/fulfillments/{ref}/return' => 'fulfillments.return',
        'POST regional/v1/fulfillments/{ref}/inspect' => 'fulfillments.inspect',
        'POST regional/v1/fulfillments/{ref}/complete' => 'fulfillments.complete',
        'GET regional/v1/settlements' => 'settlements.index',
        'GET regional/v1/settlements/{ref}' => 'settlements.show',
        'POST regional/v1/settlements/{ref}/prepare' => 'settlements.prepare',
        'POST regional/v1/settlements/{ref}/review' => 'settlements.review',
        'POST regional/v1/settlements/{ref}/void' => 'settlements.void',
        'POST regional/v1/settlements/{ref}/ack' => 'settlements.ack',
        'GET regional/v1/requests' => 'scene.requests',
        'GET regional/v1/requests/{ref}' => 'scene.request',
        'POST regional/v1/requests/{ref}/proposals' => 'scene.proposals',
        'POST regional/v1/requests/{ref}/proposal-review' => 'scene.proposal-review',
        'POST regional/v1/requests/{ref}/quotes' => 'scene.quotes',
        'POST regional/v1/requests/{ref}/quote-transition' => 'scene.quote-transition',
        'POST regional/v1/requests/{ref}/quote-review' => 'scene.quote-review',
        'GET regional/v1/quotes' => 'scene.commitments',
        'GET regional/v1/quotes/{ref}' => 'scene.commitment',
        'POST regional/v1/quotes/{ref}/holds' => 'scene.commitments.hold',
        'POST regional/v1/quotes/{ref}/release' => 'scene.commitments.release',
        'POST regional/v1/quotes/{ref}/commercial-record' => 'scene.commitments.record',
        'POST regional/v1/quotes/{ref}/commercial-review' => 'scene.commitments.review',
        'GET regional/v1/skill-decisions' => 'skills.decisions',
        'POST regional/v1/skill-decisions/licenses' => 'skills.license',
        'POST regional/v1/skill-decisions/claims' => 'skills.device',
        'POST regional/v1/skill-decisions/{ref}/freeze' => 'skills.freeze',
        'GET regional/v1/service-tickets' => 'service.tickets',
        'GET regional/v1/service-tickets/{ref}' => 'service.tickets.detail',
        'POST regional/v1/service-tickets/{ref}/assign' => 'service.tickets.assign',
        'POST regional/v1/service-tickets/{ref}/complete' => 'service.tickets.complete',
        'GET regional/v1/projects' => 'service.projects',
        'GET regional/v1/projects/{ref}' => 'service.projects.detail',
        'POST regional/v1/projects/{ref}/tasks/{task}/assign' => 'service.projects.assign',
        'POST regional/v1/projects/{ref}/tasks/{task}/complete' => 'service.projects.complete',
        'GET regional/v1/project-reviews' => 'service.reviews',
        'GET regional/v1/project-reviews/{ref}' => 'service.reviews.detail',
        'POST regional/v1/project-reviews/{ref}/evaluate' => 'service.reviews.evaluate',
        'POST regional/v1/project-reviews/{ref}/review' => 'service.reviews.review',
        'POST regional/v1/project-reviews/{ref}/cancel' => 'service.reviews.cancel',
        'POST regional/v1/project-reviews/{ref}/rectify' => 'service.reviews.rectify',
        'POST regional/v1/project-reviews/{ref}/returned' => 'service.reviews.returned',
        'POST regional/v1/project-reviews/{ref}/resolve' => 'service.reviews.resolve',
        'POST regional/v1/project-reviews/{ref}/record' => 'service.reviews.record',
        'POST regional/v1/project-reviews/{ref}/verify' => 'service.reviews.verify',
        'POST regional/v1/project-reviews/{ref}/settle' => 'service.reviews.settle',
        'GET regional/v1/hq/summary' => 'hq.summary',
        'GET regional/v1/migration-batches' => 'migration.index',
        'GET regional/v1/migration-batches/{ref}/reconciliation' => 'migration.reconciliation',
        'GET regional/v1/audits' => 'audits',
    ];

    public static function handle(Application $app, Request $request): Response
    {
        if (getenv('PC_REGION_ENABLED', true) !== 'true' || getenv('PC_ADMIN_REGION_SWITCH', true) !== 'true'
            || getenv('PC_ADMIN_WORKSPACE', true) !== 'true') {
            return self::refuse(404);
        }
        $permit = null;
        try {
            $pin = Deployment::fromProcess();
            $registration = json_decode((string) getenv('PC_ADMIN_DEPLOYMENT', true), true, 8, JSON_THROW_ON_ERROR);
            $prefix = $registration['prefix'] ?? null;
            Deployment::require(is_string($prefix) && preg_match('/^[a-zA-Z0-9_-]+$/D', $prefix)
                && ! in_array(strtolower($prefix), ['api', 'sanctum'], true)
                && ($registration['origin'] ?? null) === $request->getSchemeAndHttpHost());
            $path = explode('?', $request->getRequestUri(), 2)[0];
            $start = '/'.$prefix.'/';
            $method = $request->getRealMethod();
            $local = substr($path, strlen($start));
            if (preg_match('~^regional/v1/grants/[a-f0-9-]{36}$~D', $local)) {
                $local = 'regional/v1/grants/{ref}';
            }
            if (preg_match('~^regional/v1/markets/[a-f0-9-]{36}/features$~D', $local)) {
                $local = 'regional/v1/markets/{ref}/features';
            }
            if (preg_match('~^regional/v1/audits/exports/[a-f0-9-]{36}(/file)?$~D', $local, $matches)) {
                $local = 'regional/v1/audits/exports/{ref}'.($matches[1] ?? '');
            }
            if (preg_match('~^regional/v1/resources/[a-f0-9-]{36}/pause$~D', $local)) {
                $local = 'regional/v1/resources/{ref}/pause';
            }
            if (preg_match('~^regional/v1/offers/[a-f0-9-]{36}/prices$~D', $local)) {
                $local = 'regional/v1/offers/{ref}/prices';
            }
            if (preg_match('~^regional/v1/listings/[a-f0-9-]{36}/(publish|withdraw)$~D', $local, $matches)) {
                $local = 'regional/v1/listings/{ref}/'.$matches[1];
            }
            if (preg_match('~^regional/v1/partners/[a-f0-9-]{36}(/review|/capabilities)?$~D', $local, $matches)) {
                $local = 'regional/v1/partners/{ref}'.($matches[1] ?? '');
            }
            if (preg_match('~^regional/v1/masters/[a-f0-9-]{36}(/publish|/withdraw)?$~D', $local, $matches)) {
                $local = 'regional/v1/masters/{ref}'.($matches[1] ?? '');
            }
            // UUID 只替换整段，方法、完整模板和路由名仍须匹配封闭名单。
            if (! str_contains($local, '{') && str_starts_with($local, 'regional/v1/')) {
                $local = preg_replace('~(?<=/)[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?=/|$)~D', '{ref}', $local);
            }
            $local = str_replace('regional/v1/projects/{ref}/tasks/{ref}/', 'regional/v1/projects/{ref}/tasks/{task}/', $local);
            $name = self::ROUTES[$method.' '.$local] ?? null;
            if ($name === 'switch.accept' && ($request->query->count() || $request->getRequestUri() !== $path)) {
                return self::refuse(404);
            }
            if ($pin->value('region') === 'CN' && ($name === 'authenticate' || ($registration['transfers']['exchange'] ?? null) !== true)) {
                return self::refuse(404);
            }
            if (! $name || ! str_starts_with($path, $start) || $method !== $request->getMethod()
                || $request->headers->has('X-Forwarded-For') || $request->request->has('_method')
                || ($method === 'GET' && $request->getContent() !== '')
                || ($method !== 'GET' && $name !== 'switch.accept' && $request->headers->get('Origin') !== $registration['origin'])) {
                return self::refuse(404);
            }
            if (! ($permit = RegionAdmission::acquire($pin, false))) {
                return self::refuse(429);
            }
            $app->instance(self::class, new self);
            $runtime = RegionRuntime::attach($app, $pin, 'http');
            $app->afterBootstrapping(LoadConfiguration::class, static function () use ($app, $prefix) {
                $cfg = $app['config'];
                Deployment::require($cfg['app.admin_url'] === $prefix && $cfg['admin.region_switch'] === true);
                $cfg->set('session.cookie', $cfg['session.cookie'].'-admin');
                $cfg->set('session.expire_on_close', true);
            });
            $app->instance('request', $request);
            $kernel = $app->make(Kernel::class);
            $kernel->bootstrap();

            return $runtime->run(static function () use ($app, $request, $name, $kernel) {
                AdminInstallation::verify($request);
                $route = $app['router']->getRoutes()->match($request);
                if ($route->getName() !== 'admin.regional.'.$name) {
                    return self::refuse(404);
                }
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                if (($name === 'switch.accept' && $response->getStatusCode() !== 303)
                    || ($response->isClientError() && str_starts_with($request->getPathInfo(), '/'.config('app.admin_url').'/regional/v1/'))) {
                    // 无有效凭据的请求不能用匿名会话覆盖另一标签已经完成的登录。
                    $response->headers->remove('Set-Cookie');
                }
                if ($response->isRedirection() && (! $response->isRedirect() || $response->getStatusCode() !== 303
                    || ! str_starts_with((string) $response->headers->get('Location'), $request->getSchemeAndHttpHost().'/'))) {
                    return self::refuse(403);
                }
                if ($response->getStatusCode() >= 500) {
                    return self::refuse(503);
                }
                $response->headers->set('Cache-Control', 'private, no-store');
                $response->headers->set('Referrer-Policy', 'strict-origin');
                $response->headers->set('X-Frame-Options', 'DENY');

                return $response;
            });
        } catch (Throwable) {
            return self::refuse(503);
        } finally {
            if ($permit) {
                if ($app->resolved('db') && $app['db'] instanceof RegionalDatabase) {
                    $app['db']->disconnect('mysql');
                }
                $permit->release();
            }
        }
    }

    private static function refuse(int $status): Response
    {
        return new Response('', $status, ['Cache-Control' => 'private, no-store']);
    }
}
