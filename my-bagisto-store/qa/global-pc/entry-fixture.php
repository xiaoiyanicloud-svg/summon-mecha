<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$identity, $pdo] = check();
    demand($identity['role'] === 'schema', 'SCHEMA_ROLE');
    $region = $identity['region'];
    // A.2 只建立路由与查询契约依赖的字段。正式全量结构按 B.1 验证。
    $pdo->exec('CREATE TABLE business_markets (id BIGINT UNSIGNED PRIMARY KEY, code VARCHAR(32) UNIQUE,
        label_i18n JSON, country CHAR(2), channel_id INT UNSIGNED, currency CHAR(3), exponent INT UNSIGNED,
        status VARCHAR(20), policy_rev BIGINT UNSIGNED)');
    $pdo->exec('CREATE TABLE service_areas (id BIGINT UNSIGNED PRIMARY KEY, ref CHAR(36) UNIQUE,
        market_id BIGINT UNSIGNED, area_code VARCHAR(80), subdivision VARCHAR(80), city_code VARCHAR(80),
        label_i18n JSON, timezone VARCHAR(64), mode VARCHAR(16), status VARCHAR(16),
        valid_from DATETIME, valid_to DATETIME NULL)');
    $pdo->exec('CREATE TABLE market_features (market_id BIGINT UNSIGNED, area_key VARCHAR(80),
        entry VARCHAR(16), flow VARCHAR(16), feature VARCHAR(96), enabled BOOL DEFAULT 0,
        effective_at DATETIME, expires_at DATETIME NULL)');
    $channel = $pdo->query('SELECT id,code FROM channels')->fetch(\PDO::FETCH_ASSOC);
    demand($channel && $channel['code'] === 'default', 'CHANNEL');
    $markets = $region === 'cn' ? ['test-cn'] : ['test-a', 'test-b'];
    $refs = [];
    foreach ([...$markets, 'hidden', 'unbound', 'paused'] as $i => $code) {
        $marketId = $i + 1;
        $labels = json_encode(['en' => 'Test '.$code, 'ja' => 'テスト '.$code, 'zh' => '合成 '.$code]);
        $pdo->prepare('INSERT INTO business_markets VALUES (?,?,?,?,?,?,?,?,?)')->execute([
            $marketId, $code, $labels, 'ZZ', $channel['id'], $region === 'cn' ? 'CNY' : 'USD', 2,
            match ($code) { 'hidden' => 'draft', 'paused' => 'paused', default => 'published' }, 1,
        ]);
        foreach (['onsite', 'remote', 'shipping'] as $i => $mode) {
            $ref = $pdo->query('SELECT UUID()')->fetchColumn();
            $refs[$code][] = $ref;
            $pdo->prepare("INSERT INTO service_areas VALUES (?,?,?,?,?,?,?,'UTC',?,?,'2020-01-01',NULL)")
                ->execute([$marketId * 10 + $i, $ref, $marketId, 'test-'.$i, 'S', 'City'.$i, $labels,
                    $mode, $i === 2 ? 'paused' : 'published']);
        }
        foreach (['*', 'test-0', 'test-1'] as $area) {
            $pdo->prepare("INSERT INTO market_features VALUES (?,?,'pc','rent','display',?,'2020-01-01',NULL)")
                ->execute([$marketId, $area, $area === 'test-1' ? 0 : 1]);
        }
    }
    echo json_encode(['ok' => true, 'refs' => $refs]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => reason($e)]);
    exit(1);
}
