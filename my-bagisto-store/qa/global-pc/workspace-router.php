<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Http\Request;

// 仅供隔离 HTTP 测试，不允许访问复制目录中 public 之外的文件。
require __DIR__.'/laravel.php';

try {
    demand(PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1', 'LOCAL_HTTP');
    $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
    if (preg_match('~^/themes/admin/default/[A-Za-z0-9_.@/\-]+\.(?:css|js|png|jpg|jpeg|svg|woff|woff2|ttf|webp|ico)$~iD', $path)) {
        $public = realpath(getcwd().'/public');
        $file = realpath($public.$path);
        if ($file && str_starts_with($file, $public.DIRECTORY_SEPARATOR.'themes'.DIRECTORY_SEPARATOR.'admin'.DIRECTORY_SEPARATOR.'default'.DIRECTORY_SEPARATOR) && is_file($file)) {
            return false;
        }
    }
    $_SERVER['SCRIPT_FILENAME'] = getcwd().'/public/index.php';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    $app = launch();
    $pipe = getenv('PC_QA_STAFF_PIPE', true) === 'true';
    $staff = target()['role'] === 'staff';
    demand((in_array(target()['role'], ['region', 'staff'], true) && target()['region'] === 'intl')
        || ($pipe && $staff && target()['region'] === 'cn'), 'STAFF_POOL');
    if ($pipe) {
        demand($staff && getenv('APP_ENV', true) === 'testing', 'STAFF_PIPE');
        $app->instance(\Webkul\Shop\Services\Region\StaffTransport::class, new class extends \Webkul\Shop\Services\Region\StaffTransport
        {
            public function post(string $url, array $envelope): array
            {
                $out = fopen('php://stdout', 'wb');
                fwrite($out, json_encode([$url, $envelope], JSON_THROW_ON_ERROR)."\n");
                fflush($out);
                $response = fgets(fopen('php://stdin', 'rb'), 16384);

                return json_decode((string) $response, true, 8, JSON_THROW_ON_ERROR);
            }
        });
    }
    $fault = getenv('PC_QA_MISSING_POLICY', true);
    if ($fault !== false) {
        demand($staff && getenv('APP_ENV', true) === 'testing'
            && in_array($fault, ['admin.regional_acl', 'admin_route_permissions.regional_routes'], true), 'ONLY_REMOVE_QA_GRANT');
        $app->booted(static function () use ($app, $fault) {
            $entries = $app['config']->get($fault);
            demand(isset($entries['admin.regional.markets']), 'EXPECTED_MAPPING');
            unset($entries['admin.regional.markets']);
            $app['config']->set($fault, $entries);
        });
    }
    $app->afterResolving(\Illuminate\Contracts\Debug\ExceptionHandler::class, static function ($handler) {
        $handler->reportable(static function (\Throwable $error) {
            $records = [];
            do {
                // 只分类，不输出请求、令牌、异常明文或用户数据。
                $message = $error->getMessage();
                $type = match (true) {
                    str_contains($message, 'Maximum execution time') => 'timeout',
                    str_contains($message, 'Allowed memory size') => 'memory',
                    str_contains($message, 'already in use'), str_contains($message, 'Cannot redeclare') => 'duplicate',
                    str_contains($message, 'not found'), str_contains($message, 'Failed opening') => 'missing',
                    str_contains($message, 'not defined') => 'unregistered',
                    default => 'unknown',
                };
                $records[] = [get_class($error), basename($error->getFile()), $error->getLine(), $type];
            } while ($error = $error->getPrevious());
            file_put_contents(getcwd().'/storage/framework/qa-staff-errors', json_encode($records)."\n", FILE_APPEND | LOCK_EX);
        });
    });
    \Webkul\Admin\Services\Regional\AdminHttp::handle($app, Request::capture())->send();
} catch (\Throwable $e) {
    http_response_code(503);
    reportFailure($e, 'workspace');
}
