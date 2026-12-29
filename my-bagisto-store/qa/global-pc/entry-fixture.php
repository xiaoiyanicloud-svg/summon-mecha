<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$identity, $pdo] = check();
    demand($identity['role'] === 'schema', 'SCHEMA_ROLE');
    $region = $identity['region'];
    demand((int) $pdo->query('SELECT COUNT(*) FROM business_markets')->fetchColumn() === 0, 'MARKETS_EXIST');
    $channel = $pdo->query('SELECT id,code FROM channels')->fetch(\PDO::FETCH_ASSOC);
    demand($channel && $channel['code'] === 'default', 'CHANNEL');
    $markets = $region === 'cn' ? ['test-cn'] : ['test-a', 'test-b'];
    $secondary = null;
    $pdo->beginTransaction();
    if ($region === 'intl') {
        demand($pdo->exec("INSERT INTO channels (code,theme,hostname,root_category_id,default_locale_id,base_currency_id)
            SELECT 'qa-b','default','test-b.example.invalid',c.root_category_id,l.id,u.id
            FROM channels c JOIN locales l ON l.code='ja' JOIN currencies u ON u.code='JPY'
            WHERE c.code='default'") === 1, 'SECOND_CHANNEL');
        $secondary = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO channel_currencies (channel_id,currency_id)
            SELECT id,base_currency_id FROM channels WHERE code='qa-b'");
        $pdo->exec("INSERT INTO channel_locales (channel_id,locale_id)
            SELECT c.id,l.id FROM channels c JOIN locales l ON l.code IN ('ja','en') WHERE c.code='qa-b'");
        $pdo->exec("INSERT INTO channel_translations (channel_id,locale,name,home_seo)
            SELECT c.id,l.code,'QA-B','{}' FROM channels c JOIN locales l ON l.code IN ('ja','en') WHERE c.code='qa-b'");
    }
    if (($argv[1] ?? '') === 'channels-only') {
        demand($region === 'intl' && $secondary > 0, 'TARGET_CHANNELS');
        $pdo->commit();
        echo json_encode(['ok' => true]);
        exit;
    }
    $actor = $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
    if (! $actor) {
        $role = $pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1')->fetchColumn();
        demand((bool) $role, 'ROLE');
        $pdo->prepare("INSERT INTO admins (name,email,password,role_id,status)
            VALUES ('QA fixture','qa-market@example.invalid',?,?,0)")->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT), $role]);
        $actor = $pdo->lastInsertId();
    }
    $refs = [];
    foreach ([...$markets, 'hidden', 'unbound', 'paused'] as $i => $code) {
        $marketId = $i + 1;
        $zone = match ($code) { 'test-cn' => 'Asia/Shanghai', 'test-b' => 'Asia/Tokyo', default => 'UTC' };
        $currency = $region === 'cn' ? 'CNY' : ($code === 'test-b' ? 'JPY' : 'USD');
        $labels = json_encode(['en' => 'Test '.$code, 'ja' => 'テスト '.$code, 'zh' => '合成 '.$code]);
        $pdo->prepare('INSERT INTO business_markets (id,ref,code,label_i18n,country,channel_id,currency,exponent,timezone,status,policy_rev,created_at,updated_at)
            VALUES (?,UUID(),?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())')->execute([
            $marketId, $code, $labels, 'ZZ', $code === 'test-b' ? $secondary : $channel['id'], $currency,
            $currency === 'JPY' ? 0 : 2, $zone,
            match ($code) { 'hidden' => 'draft', 'paused' => 'paused', default => 'published' }, 1,
        ]);
        foreach (['onsite', 'remote', 'shipping'] as $i => $mode) {
            $ref = $pdo->query('SELECT UUID()')->fetchColumn();
            $refs[$code][] = $ref;
            $pdo->prepare("INSERT INTO service_areas (id,ref,market_id,area_code,subdivision,city_code,label_i18n,timezone,mode,status,valid_from,valid_to,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,'2020-01-01',NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
                ->execute([$marketId * 10 + $i, $ref, $marketId, 'test-'.$i, 'S', 'City'.$i, $labels, $zone,
                    $mode, $i === 2 ? 'paused' : 'published']);
        }
        foreach (['*', 'test-0', 'test-1'] as $area) {
            $pdo->prepare("INSERT INTO market_features (market_id,area_key,entry,flow,feature,value,enabled,effective_at,expires_at,changed_by,created_at,updated_at)
                VALUES (?,?,'pc','rent','display',JSON_OBJECT('schema',1),?,'2020-01-01',NULL,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
                ->execute([$marketId, $area, $area === 'test-1' ? 0 : 1, $actor]);
        }
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'refs' => $refs]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => reason($e), 'at' => $e->getLine()]);
    exit(1);
}
