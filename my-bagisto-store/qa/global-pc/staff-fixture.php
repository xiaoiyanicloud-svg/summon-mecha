<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$target, $pdo] = check();
    demand($target['role'] === 'schema', 'STAFF_FIXTURE');
    $input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $step = $argv[1] ?? '';
    $pdo->beginTransaction();
    $out = [];
    if ($step === 'seed') {
        $role = $pdo->query("SELECT id FROM roles WHERE permission_type='all' LIMIT 1")->fetchColumn();
        demand($role && ! $pdo->query('SELECT COUNT(*) FROM admin_identity_links')->fetchColumn(), 'FIRST_LINK');
        foreach (['approver', 'supervisor', 'shared', 'localuser'] as $actor) {
            $pdo->prepare('INSERT INTO admins (name,email,password,role_id,status) VALUES (?,?,?,?,1)')->execute([
                'QA '.$actor, $actor.'@example.invalid', password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 4]), $role,
            ]);
            $out[$actor] = (int) $pdo->lastInsertId();
        }
    } elseif ($step === 'exports') {
        $out['tasks'] = $pdo->query('SELECT region,market_key,status,row_count,attempts,file_hash IS NOT NULL AS sealed,
            purged_at IS NOT NULL AS purged FROM admin_audit_exports ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['checks'] = $pdo->query("SELECT result, COUNT(*) FROM admin_region_audits
            WHERE action='regional.audit.export' GROUP BY result ORDER BY result")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $out['receipts'] = (int) $pdo->query("SELECT COUNT(*) FROM business_idempotency_keys WHERE operation='regional.audit.export'")->fetchColumn();
    } elseif ($step === 'order-identity-fixture') {
        // 复用旧 TobOrderController::create 所填的两组多态关联，避免只给 customer_id 的极简样本无法解析。
        $stmt = $pdo->prepare("UPDATE orders o JOIN customers c ON c.id=o.customer_id
            JOIN channels ch ON ch.id=o.channel_id SET o.customer_type=?,o.channel_type=?,o.customer_email=c.email,
            o.customer_first_name=c.first_name,o.customer_last_name=c.last_name
            WHERE o.id=701 AND o.increment_id='QA-SAME-701' AND o.channel_name='test-cn'
            AND o.customer_id=101 AND o.customer_type IS NULL AND o.channel_type IS NULL AND c.email='case01@example.invalid'");
        demand($target['region'] === 'cn' && $stmt->execute([\Webkul\Customer\Models\Customer::class, \Webkul\Core\Models\Channel::class])
            && $stmt->rowCount() === 1, 'ORDER_VIEW_IDENTITY');
        $out['bound'] = true;
    } elseif ($step === 'order-view-fixture') {
        demand($target['region'] === 'cn' && $pdo->exec("UPDATE order_payment p
            JOIN orders o ON o.id=p.order_id SET p.method='cashondelivery'
            WHERE o.id=701 AND o.increment_id='QA-SAME-701' AND o.channel_name='test-cn'
            AND p.method='manual_qa' AND p.method_title='QA'") === 1, 'ORDER_VIEW_FIXTURE');
        $out['method'] = 'cashondelivery';
    } elseif ($step === 'order-check') {
        $out['orders'] = $pdo->query("SELECT id,increment_id,status,order_currency_code,channel_name FROM orders WHERE id IN (701,702)
            ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $out['comments'] = $pdo->query("SELECT order_id,comment,customer_notified FROM order_comments
            WHERE order_id IN (701,702) ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $out['same'] = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE id=701 AND increment_id='QA-SAME-701'")->fetchColumn();
    } elseif ($step === 'matrix') {
        $roles = $target['region'] === 'cn' ? ['headquarters'] : ['operator', 'finance'];
        demand(array_keys($input['roles']) === $roles && $pdo->query('SELECT COUNT(*) FROM admin_identity_links')->fetchColumn() == 2, 'MATRIX');
        foreach ($input['roles'] as $name => $permissions) {
            $pdo->prepare("INSERT INTO roles (name,permission_type,permissions) VALUES (?,'custom',?)")
                ->execute(['QA '.$name, json_encode($permissions, JSON_THROW_ON_ERROR)]);
            $role = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO admins (name,email,password,role_id,status) VALUES (?,?,?,?,1)')->execute([
                'QA '.$name, $name.'@example.invalid', password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 4]), $role,
            ]);
            $out[$name] = (int) $pdo->lastInsertId();
        }
    } elseif ($step === 'policies') {
        foreach ($pdo->query("SELECT id,ref,code,policy_rev FROM business_markets WHERE code IN ('test-cn','test-a','test-b')")
            ->fetchAll(\PDO::FETCH_ASSOC) as $m) {
            $query = $pdo->prepare('SELECT area_key,entry,flow,feature,enabled,row_version FROM market_features WHERE market_id=? ORDER BY id');
            $query->execute([$m['id']]);
            $items = $query->fetchAll(\PDO::FETCH_ASSOC);
            $out[$m['code']] = ['ref' => $m['ref'], 'revision' => (int) $m['policy_rev'], 'rows' => count($items),
                'digest' => hash('sha256', json_encode($items, JSON_THROW_ON_ERROR))];
        }
        $out['applied'] = (int) $pdo->query("SELECT COUNT(*) FROM admin_region_audits
            WHERE action='market.configure' AND result IN ('changed','created')")->fetchColumn();
        $out['denied'] = (int) $pdo->query("SELECT COUNT(*) FROM admin_region_audits WHERE result='denied'")->fetchColumn();
        $out['receipts'] = (int) $pdo->query("SELECT COUNT(*) FROM business_idempotency_keys WHERE operation='market.configure'")->fetchColumn();
    } elseif ($step === 'expire') {
        $stmt = $pdo->prepare("UPDATE admin_region_grants SET expires_at='2021-01-01 00:00:00'
            WHERE subject=? AND target_region=? AND market_key=? AND valid_from < '2021-01-01'");
        $stmt->execute([$input['subject'], $input['region'], $input['market']]);
        demand($stmt->rowCount() === 1, 'EXPIRE_ONE');
    } elseif ($step === 'leases') {
        foreach (['issued', 'received'] as $dir) {
            $stmt = $pdo->prepare('SELECT COUNT(*) total, COALESCE(SUM(activated_at IS NOT NULL),0) accepted,
                COALESCE(SUM(revoked_at IS NOT NULL),0) revoked, COUNT(DISTINCT session_hash) bindings
                FROM admin_switch_sessions WHERE direction=?');
            $stmt->execute([$dir]);
            $out[$dir] = array_map('intval', $stmt->fetch(\PDO::FETCH_ASSOC));
        }
        $out['withdrawals'] = (int) $pdo->query("SELECT COUNT(*) FROM admin_region_audits WHERE action='regional.revoke'")->fetchColumn();
        $raw = '';
        foreach (['admin_switch_tickets', 'admin_switch_sessions', 'admin_region_audits'] as $table) {
            $raw .= json_encode($pdo->query('SELECT * FROM '.$table)->fetchAll(\PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
        }
        foreach ($input['secrets'] as $secret) {
            demand(strlen($secret) === 64 && ! str_contains($raw, $secret), 'RAW_SECRET');
        }
    } elseif ($step === 'report') {
        foreach ([
            'issued' => 'SELECT COUNT(*) FROM admin_switch_tickets',
            'live' => 'SELECT COUNT(*) FROM admin_switch_tickets WHERE revoked_at IS NULL AND used_at IS NULL AND expires_at>UTC_TIMESTAMP(6)',
            'revoked' => 'SELECT COUNT(*) FROM admin_switch_tickets WHERE revoked_at IS NOT NULL',
            'consumed' => 'SELECT COUNT(*) FROM admin_switch_tickets WHERE used_at IS NOT NULL',
            'changes' => "SELECT COUNT(*) FROM admin_region_audits WHERE action='regional.grants.write' AND result IN ('revoked','changed')",
            'denied' => "SELECT COUNT(*) FROM admin_region_audits WHERE result='denied'",
            'receipts' => "SELECT COUNT(*) FROM business_idempotency_keys WHERE operation='regional.grants.write'",
            'subjects' => 'SELECT COUNT(*) FROM admin_identity_links',
        ] as $key => $sql) {
            $out[$key] = (int) $pdo->query($sql)->fetchColumn();
        }
        $out['reasons'] = $pdo->query("SELECT reason FROM admin_region_audits WHERE action='regional.grants.write'
            AND result IN ('revoked','changed') ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $raw = '';
        foreach (['admin_switch_tickets', 'admin_region_audits', 'business_idempotency_keys'] as $table) {
            $raw .= json_encode($pdo->query('SELECT * FROM '.$table)->fetchAll(\PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
        }
        foreach (($input['secrets'] ?? []) as $secret) {
            demand(strlen($secret) === 64 && ! str_contains($raw, $secret), 'RAW_SECRET');
            demand(str_contains($raw, hash('sha256', $secret)), 'NO_DIGEST');
        }
        $out['digests'] = count($input['secrets'] ?? []);
        $out['maxLifetime'] = (int) $pdo->query('SELECT MAX(TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at)) FROM admin_switch_tickets')->fetchColumn();
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'values' => $out]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
