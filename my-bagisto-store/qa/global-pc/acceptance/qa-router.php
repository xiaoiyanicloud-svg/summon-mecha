<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

// 从启动器指定的原有 guard 引导，不从项目工作树加载配置。
require_once ini_get('auto_prepend_file');
demand(PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1', 'LOOPBACK');
$role = target()['role'];
$entry = match ($role) {
    'region', 'pc_http', 'pc_intake', 'pc_receipt', 'pc_proof', 'pc_claim', 'pc_cooperate', 'pc_advisor', 'pc_member', 'pc_addressfail', 'pc_trade', 'pc_snapshot' => 'region-http.php',
    'py01_hook', 'pc_hookfail', 'pc_return' => 'region-payment-hook.php',
    default => throw new \RuntimeException('QA_ROLE'),
};
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = getcwd().'/public/index.php';
require getcwd().'/bootstrap/'.$entry;
