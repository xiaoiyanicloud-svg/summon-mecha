<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

function customer(\PDO $pdo, int $id, string $region, string $password): void
{
    $pdo->prepare('INSERT INTO customers (id,first_name,last_name,email,password,customer_group_id,channel_id,status,is_verified)
        VALUES (?,?,?,?,?,1,1,1,1)')->execute([$id, 'QA', $region, $id === 101 ? 'case01@example.invalid' : $region.'-02@example.invalid',
        password_hash($password, PASSWORD_BCRYPT, ['cost' => 4])]);
}

function place(\PDO $pdo, string $market, int $id): void
{
    $stmt = $pdo->prepare("INSERT INTO orders (id,increment_id,customer_id,is_guest,channel_id,channel_name,
        order_currency_code,channel_currency_code,base_currency_code,status,created_at,updated_at)
        SELECT ?,?,101,0,channel_id,code,currency,currency,currency,'pending','2020-01-01','2020-01-01'
        FROM business_markets WHERE code=?");
    $stmt->execute([$id, 'QA-SAME-'.$id, $market]);
    demand($stmt->rowCount() === 1, 'ORDER');
    $pdo->prepare("INSERT INTO payment_transaction (order_id,out_trade_no,status,amount)
        VALUES (?,?,'pending',0)")->execute([$id, 'QA-EXT-'.$id]);
    $pdo->prepare("INSERT INTO order_payment (order_id,method,method_title) VALUES (?,'manual_qa','QA')")->execute([$id]);
    $field = $pdo->query("SHOW COLUMNS FROM addresses LIKE 'address'")->fetchColumn() ? 'address' : 'address1';
    foreach (['order_billing', 'order_shipping'] as $type) {
        $pdo->prepare("INSERT INTO addresses (order_id,address_type,first_name,last_name,$field,city,country,phone,email)
            VALUES (?,?,'QA',?,?,'City0','ZZ','10000000001','case01@example.invalid')")->execute([$id, $type, $market, 'QA '.$market]);
    }
}

$mode = $argv[1] ?? '';
try {
    [$target, $pdo] = check();
    demand($target['role'] === 'schema', 'SCHEMA_ROLE');
    $region = $target['region'];
    $first = $region === 'cn' ? 'test-cn' : 'test-a';
    $input = json_decode(stream_get_contents(STDIN), true, 4, JSON_THROW_ON_ERROR);
    $data = [];
    if ($mode === 'numbers') {
        demand($region === 'cn' && (int) $pdo->query('SELECT (SELECT COUNT(*) FROM customers)+(SELECT COUNT(*) FROM products)')->fetchColumn() === 0, 'NOT_EMPTY');
        $pdo->exec('ALTER TABLE customers AUTO_INCREMENT=101');
        $pdo->exec('ALTER TABLE products AUTO_INCREMENT=501');
    } elseif ($mode === 'populate') {
        $pdo->beginTransaction();
        if ($region === 'intl') {
            customer($pdo, 101, $region, $input['password']);
            $pdo->exec("INSERT INTO products (id,sku,type,attribute_family_id) VALUES (501,'QA-BASE-501','simple',1)");
            demand($pdo->exec("INSERT INTO product_channels (product_id,channel_id)
                SELECT 501,id FROM channels WHERE code IN ('default','qa-b')") === 2, 'PRODUCT_CHANNELS');
            place($pdo, 'test-b', 702);
        }
        customer($pdo, 102, $region, bin2hex(random_bytes(32)));
        place($pdo, $first, 701);
        // 同一市场上限与同名地点都有允许标记，但区域上限和签约主体仍会限制交易。
        foreach (['order', 'quote', 'consult', 'fulfill'] as $flag) {
            $stmt = $pdo->prepare("INSERT INTO market_features
                (market_id,area_key,entry,flow,feature,value,enabled,effective_at,expires_at,changed_by,created_at,updated_at)
                SELECT market_id,area_key,entry,flow,?,value,enabled,effective_at,IF(?='consult','2020-01-02',NULL),changed_by,created_at,updated_at
                FROM market_features WHERE market_id=1 AND feature='display'");
            $stmt->execute([$flag, $flag]);
            demand($stmt->rowCount() === 3, 'FEATURES');
        }
        $pdo->exec("INSERT INTO market_features
            (market_id,area_key,entry,flow,feature,value,effective_at,changed_by,created_at,updated_at)
            SELECT market_id,area_key,entry,'buy','display',value,effective_at,changed_by,created_at,updated_at
            FROM market_features WHERE market_id=1 AND feature='display' AND flow='rent'");
        demand((int) $pdo->query("SELECT COUNT(*) FROM market_features WHERE flow='buy' AND enabled=0")->fetchColumn() === 3, 'DEFAULT_OFF');
        $pdo->commit();
    } elseif ($mode === 'assert') {
        $row = $pdo->query("SELECT password FROM customers WHERE id=101 AND email='case01@example.invalid'")->fetchColumn();
        demand(is_string($row) && password_verify($input['password'], $row) && ! password_verify($input['wrong'], $row), 'IDENTITY');
        demand((int) $pdo->query("SELECT COUNT(*) FROM customers WHERE id IN (101,102)")->fetchColumn() === 2, 'CUSTOMERS');
        demand((int) $pdo->query("SELECT COUNT(*) FROM products WHERE id=501 AND sku='QA-BASE-501'")->fetchColumn() === 1, 'PRODUCT');
        $data['orders'] = $pdo->query("SELECT m.code market,o.id,o.increment_id,p.out_trade_no,o.order_currency_code currency
            FROM orders o INNER JOIN payment_transaction p ON p.order_id=o.id
            INNER JOIN business_markets m ON m.channel_id=o.channel_id AND m.code IN ('test-cn','test-a','test-b')
            WHERE o.customer_id=101 AND o.id IN (701,702) AND p.status='pending' AND p.amount=0
            ORDER BY o.id")->fetchAll(\PDO::FETCH_ASSOC);
        $data['customers'] = [101, 102];
        $data['product'] = 501;
        $data['passwords'] = ['local' => true, 'other' => false];
        $tables = ['business_markets', 'market_features', 'service_areas', 'products', 'orders', 'payment_transaction'];
        foreach ($tables as $table) {
            $rows = $pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
            $data['digests'][$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
    } elseif ($mode === 'locks') {
        $data['counts'] = $pdo->query("SHOW GLOBAL STATUS WHERE Variable_name IN
            ('Table_locks_waited','Innodb_row_lock_waits','Innodb_row_lock_time')")->fetchAll(\PDO::FETCH_KEY_PAIR);
        demand(count($data['counts']) === 3, 'LOCK_STATS');
    } else {
        $pdo->beginTransaction();
        $sql = match ($mode) {
            'suspend' => "UPDATE business_markets SET status='paused',policy_rev=policy_rev+1 WHERE id=1",
            'market-deny' => "UPDATE market_features SET enabled=0 WHERE market_id=1 AND area_key='*' AND feature='display' AND flow='rent'",
            'area-zone' => "UPDATE service_areas SET timezone='Unknown/QA' WHERE id=10",
            'area-restore' => "UPDATE service_areas SET timezone=(SELECT timezone FROM business_markets WHERE id=1) WHERE id=10",
            'expired' => "UPDATE service_areas SET valid_to='2020-01-02' WHERE id=11",
            'b-no-coverage' => "UPDATE market_features SET enabled=0 WHERE market_id=2 AND area_key='test-0' AND flow='rent'",
            'bad-precision' => "UPDATE business_markets SET exponent=4 WHERE id=1",
            'bad-zone' => "UPDATE business_markets SET exponent=2,timezone='Unknown/QA' WHERE id=1",
            'restore' => "UPDATE business_markets SET timezone=".($region === 'cn' ? "'Asia/Shanghai'" : "'UTC'")." WHERE id=1",
            'b-wrong-currency' => "UPDATE business_markets SET currency='USD',exponent=2 WHERE id=2",
            'b-repair' => "UPDATE business_markets SET currency='JPY',exponent=0 WHERE id=2",
            default => throw new \RuntimeException('MODE'),
        };
        demand($pdo->exec($sql) === 1, 'CHANGE');
        if ($mode !== 'suspend') {
            $pdo->exec('UPDATE business_markets SET policy_rev=policy_rev+1 WHERE id='.(str_starts_with($mode, 'b-') ? '2' : '1'));
        }
        $pdo->commit();
        $data['rev'] = (int) $pdo->query('SELECT policy_rev FROM business_markets WHERE id=1')->fetchColumn();
    }
    echo json_encode(['ok' => true] + $data, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'step' => $mode, 'code' => reason($e), 'at' => $e->getLine()]);
    exit(1);
}
