<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Region\RegionHttp;

// 仅在独立测试实例复现异常。保留区域入口、请求、Guard 和中间件，分类后丢弃异常明文。
require_once ini_get('auto_prepend_file');
demand(PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1', 'LOOPBACK');
demand(getenv('APP_ENV', true) === 'testing' && in_array(target()['role'], ['pc_trade','pc_receipt','pc_intake','pc_http','region'], true), 'REPLAY_ONLY');
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getcwd().'/public/index.php';
define('LARAVEL_START', microtime(true));
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->afterResolving(ExceptionHandler::class, static function ($handler) {
    $handler->reportable(static function (\Throwable $e) {
        $records = [];
        do {
            $m = $e->getMessage();
            preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $m, $code);
            preg_match('/\b(?:into|update|table|from) [\x60\x27]?([a-z_]{3,48})\b/i', $m, $table);
            preg_match('/(?:Undefined (?:property: [^ ]*->|array key "|variable \$)|Unknown column \x27|Call to undefined method [\w\\\\]+::)(\w{2,40})/', $m, $field);
            $records[] = [get_class($e),basename($e->getFile()),$e->getLine(),$code[1]??null,$table[1]??null,$field[1]??null,
                array_slice(array_values(array_unique(array_map(static fn ($item) => basename($item['file']??'').':'.($item['line']??0),$e->getTrace()))),0,12)];
        } while ($e = $e->getPrevious());
        file_put_contents(getcwd().'/storage/framework/qa-http-errors', json_encode($records)."\n", FILE_APPEND | LOCK_EX);
    });
});
// 仅记录测试回执是否被安装器重定向，不保存完整 URL 和表单。
$app['events']->listen(\Illuminate\Foundation\Http\Events\RequestHandled::class,
    static function ($event) {
        $request=$event->request;
        if (!str_ends_with($request->getPathInfo(),'/installation-report'))return;
        $response=$event->response;
        $where=parse_url($response->headers->get('Location',''),PHP_URL_PATH);
        $safe=['ReceiptRoute',$response->getStatusCode(),$where==='/admin'?'admin':'other',
            (bool)$request->route(),file_exists(storage_path('installed'))];
        file_put_contents(getcwd().'/storage/framework/qa-http-errors', json_encode([$safe])."\n", FILE_APPEND | LOCK_EX);
    });
RegionHttp::handle($app, Request::capture())->send();
