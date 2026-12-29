<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Http\Request;

// 仅供隔离 HTTP 测试，不允许访问复制目录中 public 之外的文件。
require __DIR__.'/laravel.php';

try {
    demand(PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1', 'LOCAL_HTTP');
    $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
    if (preg_match('~^/(?:build|themes|fonts|vendor|images)/[A-Za-z0-9_.@/\-]+\.(?:css|js|png|jpg|jpeg|svg|woff|woff2|ttf|webp|ico)$~iD', $path)) {
        $public = realpath(getcwd().'/public');
        $file = realpath($public.$path);
        if ($file && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && is_file($file)) {
            return false;
        }
    }
    $_SERVER['SCRIPT_FILENAME'] = getcwd().'/public/index.php';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    $app = launch();
    $app->handleRequest(Request::capture());
} catch (\Throwable $e) {
    http_response_code(503);
    reportFailure($e, 'router');
}
