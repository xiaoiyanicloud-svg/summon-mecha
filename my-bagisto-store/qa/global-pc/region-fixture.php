<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

$step = $argv[1] ?? '';
try {
    [$identity, $pdo] = check();
    demand($identity['role'] === 'deploy', 'DEPLOY_ROLE');
    $e = target();
    demand(in_array($step, ['ok', 'copied', 'wrongRegion', 'wrongEnv', 'old', 'pending', 'duplicate'], true), 'CASE');
    demand((int) $pdo->query('SELECT COUNT(*) FROM region_identity')->fetchColumn() === 1, 'MARKERS');
    $region = strtoupper($e['region']);
    $pdo->prepare('UPDATE region_identity SET region=?, instance_tag=?, environment=?, schema_rev=?, verified_at=? WHERE id=1')
        ->execute([
            $step === 'wrongRegion' ? ($region === 'CN' ? 'INTL' : 'CN') : $region,
            $step === 'copied' ? '00000000-0000-0000-0000-000000000000' : $e['uuid'],
            $step === 'wrongEnv' ? 'unknown' : 'testing', $step === 'old' ? 'qa-0' : 'pc-1',
            in_array($step, ['pending', 'duplicate'], true) ? null : gmdate('Y-m-d H:i:s'),
        ]);
    if ($step === 'duplicate') {
        // 候选实例尚未复核，库层还必须直接拒绝第二条登记，G03 继续不可用。
        try {
            $pdo->exec('INSERT INTO region_identity SELECT 2, region, instance_tag, environment, schema_rev, verified_at FROM region_identity');
            demand(false, 'DUPLICATE_INSERTED');
        } catch (\PDOException $e) {
            demand($e->getCode() === '45000' && str_contains($e->getMessage(), 'REGION_IDENTITY_PROTECTED'), 'TRIGGER');
        }
        demand((int) $pdo->query('SELECT COUNT(*) FROM region_identity')->fetchColumn() === 1, 'DUPLICATE_INSERTED');
    }
    echo json_encode(['ok' => true, 'step' => $step], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'step' => $step, 'code' => reason($e)]);
    exit(1);
}
