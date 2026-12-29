<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

$step = $argv[1] ?? '';
try {
    [$identity, $pdo] = check();
    demand($identity['role'] === 'schema', 'SCHEMA_ROLE');
    $e = target();
    if ($step === 'create') {
        // 供 A.1 / A.2 在部署迁移出现前固定启动契约，不纳入 Laravel 迁移。
        $pdo->exec('CREATE TABLE region_identity (id INT UNSIGNED PRIMARY KEY, region VARCHAR(4) NOT NULL,
            instance_tag CHAR(36) NOT NULL, environment VARCHAR(32) NOT NULL, schema_rev VARCHAR(64) NOT NULL,
            verified_at DATETIME NULL) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO region_identity VALUES (1, 'CN', @@server_uuid, 'testing', 'qa-1', NULL)");
    }
    demand(in_array($step, ['create', 'ok', 'copied', 'wrongRegion', 'wrongEnv', 'old', 'pending', 'duplicate'], true), 'CASE');
    demand((int) $pdo->query('SELECT COUNT(*) FROM region_identity')->fetchColumn() === 1, 'MARKERS');
    $region = strtoupper($e['region']);
    $pdo->prepare('UPDATE region_identity SET region=?, instance_tag=?, environment=?, schema_rev=?, verified_at=? WHERE id=1')
        ->execute([
            $step === 'wrongRegion' ? ($region === 'CN' ? 'INTL' : 'CN') : $region,
            $step === 'copied' ? '00000000-0000-0000-0000-000000000000' : $e['uuid'],
            $step === 'wrongEnv' ? 'unknown' : 'testing', $step === 'old' ? 'qa-0' : 'qa-1',
            $step === 'pending' ? null : gmdate('Y-m-d H:i:s'),
        ]);
    if ($step === 'duplicate') {
        $pdo->exec('INSERT INTO region_identity SELECT 2, region, instance_tag, environment, schema_rev, verified_at FROM region_identity');
    }
    echo json_encode(['ok' => true, 'step' => $step], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'step' => $step, 'code' => reason($e)]);
    exit(1);
}
