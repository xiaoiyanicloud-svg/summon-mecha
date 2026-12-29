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
    demand(in_array(target()['role'], ['region', 'staff'], true) && target()['region'] === 'intl', 'INTERNATIONAL_POOL');
    $app->afterResolving(\Illuminate\Contracts\Debug\ExceptionHandler::class, static function ($handler) {
        $handler->reportable(static function (\Throwable $error) {
            $records = [];
            do {
                $records[] = [get_class($error), basename($error->getFile()), $error->getLine()];
            } while ($error = $error->getPrevious());
            file_put_contents(getcwd().'/storage/framework/qa-staff-errors', json_encode($records)."\n", FILE_APPEND | LOCK_EX);
        });
    });
    \Webkul\Admin\Services\Regional\AdminHttp::handle($app, Request::capture())->send();
} catch (\Throwable $e) {
    http_response_code(503);
    reportFailure($e, 'workspace');
}
