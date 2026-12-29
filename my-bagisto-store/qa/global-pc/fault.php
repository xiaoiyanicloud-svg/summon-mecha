<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require __DIR__.'/preflight.php';

try {
    // 真实连接的权限、标记与目标不匹配时，证明确实由对应检查拒绝。
    [$identity, $pdo] = check();
    $e = target();
    switch ($argv[1] ?? '') {
        case 'grants':
            demand($e['role'] === 'schema', 'FIXTURE');
            $e['role'] = 'app';
            break;
        case 'marker':
            $e['batch'] = 'wrong-test-batch';
            break;
        case 'instance':
            $e['serverId']++;
            break;
        case 'storage':
            $e['dir'] = $e['root'];
            break;
        default:
            throw new RuntimeException('FIXTURE');
    }
    prove($pdo, $e);
    echo json_encode(['ok' => true]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => reason($e)]);
    exit(2);
}
