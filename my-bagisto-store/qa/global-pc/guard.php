<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/preflight.php';

function guard(): array
{
    foreach ([
        'MAIL_MAILER' => 'array', 'BROADCAST_DRIVER' => 'null', 'PAYMENT_GATEWAY' => 'mock',
        'WECHAT_PAY_ENABLED' => 'false', 'CORPORATE_PAY_ENABLED' => 'false',
        'COZE_BASE_URL' => 'http://unavailable.invalid', 'QUEUE_CONNECTION' => 'database',
        'FILESYSTEM_DISK' => 'public', 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file',
        'LOG_CHANNEL' => 'single', 'SKILL_DELIVERY_CHANNEL' => 'app',
        'SKILL_DELIVERY_RETRY_EXECUTE' => 'false', 'SKILL_DELIVERY_RETRY_SCAN' => 'false',
    ] as $k => $value) {
        demand(getenv($k) === $value, 'OUTBOUND_CONFIG');
    }
    foreach (array_keys(getenv()) as $key) {
        demand(! preg_match('/^(?:AWS_|SMTP_|SMS_|MAIL_(?!MAILER$)|COZE_(?!BASE_URL$)|LLM_|OPENAI_|'.
            'WECHAT_(?!PAY_ENABLED$)|CORPORATE_PAY_(?!ENABLED$)|LOGISTICS_|DEVICE_|OFFSITE_|BACKUP_|'.
            'NOTIFY_|REDIS_|PUSHER_|SKILL_UPLOAD_KEY|APP_(?:SERVICES|PACKAGES|ROUTES|EVENTS)_CACHE)/i', $key), 'FOREIGN_CONFIG');
    }
    demand(! ini_get('allow_url_fopen') && ! ini_get('allow_url_include') && ! ini_get('ffi.enable'), 'PHP_TRANSPORT');
    foreach (['curl_exec', 'curl_multi_exec', 'stream_socket_client', 'stream_socket_sendto', 'socket_create',
        'fsockopen', 'pfsockopen', 'ftp_connect', 'mail', 'system', 'shell_exec', 'popen', 'proc_open', 'exec'] as $fn) {
        demand(! function_exists($fn), 'PHP_FUNCTION');
    }
    [$identity] = check();
    demand(getenv('APP_URL') === 'http://'.$identity['region'].'.example.invalid', 'ORIGIN');

    return $identity;
}

try {
    $identity = guard();
    if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
        echo json_encode(['ok' => true, 'identity' => $identity], JSON_THROW_ON_ERROR).PHP_EOL;
    }
} catch (\Throwable $e) {
    if (PHP_SAPI === 'cli-server') {
        http_response_code(503);
    }
    echo json_encode(['ok' => false, 'code' => reason($e)]).PHP_EOL;
    exit(2);
}
