<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$identity, $pdo] = check();
    demand($identity['role'] === 'schema', 'SCHEMA_ROLE');
    $region = $identity['region'];
    demand((int) $pdo->query('SELECT COUNT(*) FROM business_markets')->fetchColumn() === 0, 'MARKETS_EXIST');
    $actor = $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
    if (! $actor) {
        $role = $pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1')->fetchColumn();
        demand((bool) $role, 'ROLE');
        $pdo->prepare("INSERT INTO admins (name,email,password,role_id,status)
            VALUES ('QA fixture','qa-market@example.invalid',?,?,0)")->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT), $role]);
        $actor = $pdo->lastInsertId();
    }
    $channel = $pdo->query('SELECT id,code FROM channels')->fetch(\PDO::FETCH_ASSOC);
    demand($channel && $channel['code'] === 'default', 'CHANNEL');
    $markets = $region === 'cn' ? ['test-cn'] : ['test-a', 'test-b'];
    $refs = [];
    foreach ([...$markets, 'hidden', 'unbound', 'paused'] as $i => $code) {
        $marketId = $i + 1;
        $labels = json_encode(['en' => 'Test '.$code, 'ja' => 'テスト '.$code, 'zh' => '合成 '.$code]);
        $pdo->prepare('INSERT INTO business_markets (id,ref,code,label_i18n,country,channel_id,currency,exponent,timezone,status,policy_rev,created_at,updated_at)
            VALUES (?,UUID(),?,?,?,?,?,?,\'UTC\',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())')->execute([
            $marketId, $code, $labels, 'ZZ', $channel['id'], $region === 'cn' ? 'CNY' : 'USD', 2,
            match ($code) { 'hidden' => 'draft', 'paused' => 'paused', default => 'published' }, 1,
        ]);
        foreach (['onsite', 'remote', 'shipping'] as $i => $mode) {
            $ref = $pdo->query('SELECT UUID()')->fetchColumn();
            $refs[$code][] = $ref;
            $pdo->prepare("INSERT INTO service_areas (id,ref,market_id,area_code,subdivision,city_code,label_i18n,timezone,mode,status,valid_from,valid_to,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,'UTC',?,?,'2020-01-01',NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
                ->execute([$marketId * 10 + $i, $ref, $marketId, 'test-'.$i, 'S', 'City'.$i, $labels,
                    $mode, $i === 2 ? 'paused' : 'published']);
        }
        foreach (['*', 'test-0', 'test-1'] as $area) {
            $pdo->prepare("INSERT INTO market_features (market_id,area_key,entry,flow,feature,value,enabled,effective_at,expires_at,changed_by,created_at,updated_at)
                VALUES (?,?,'pc','rent','display',JSON_OBJECT('schema',1),?,'2020-01-01',NULL,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
                ->execute([$marketId, $area, $area === 'test-1' ? 0 : 1, $actor]);
        }
    }
    echo json_encode(['ok' => true, 'refs' => $refs]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => reason($e)]);
    exit(1);
}
