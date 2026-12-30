<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Reporting\MetricInternal;

// 仅内网汇总服务入口，由区域网关固定映射。不要替换 public/index.php 或公开 bootstrap 目录。
define('LARAVEL_START', microtime(true));
require __DIR__.'/../vendor/autoload.php';

MetricInternal::handle(require __DIR__.'/app.php', Request::capture())->send();
