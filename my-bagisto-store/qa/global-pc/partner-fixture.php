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
    $cn = $target['region'] === 'cn';
    $table = $cn ? 'merchant_partner_links' : 'regional_partners';
    $other = $cn ? 'regional_partners' : 'merchant_partner_links';
    $verify = $pdo->prepare("SELECT count(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?");
    $verify->execute([$other]);
    demand((int) $verify->fetchColumn() === 0, 'CROSS_TABLE');
    if ($step === 'seed') {
        if ($cn) {
            $pdo->exec("INSERT INTO cooperation_applications (application_no,coop_type,org_name,contact_name,contact_phone,status)
                VALUES ('QA-INTENT','supplier_invite','QA','QA','invalid','approved')");
            $coop = $pdo->lastInsertId();
            $pdo->exec("INSERT INTO sellers (code,name,status) VALUES ('QA-FULFIL','QA provider','active')");
            $seller = $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO merchant_profiles (customer_id,default_seller_id,coop_application_id,status,realname_status,agreement_signed_at)
                VALUES (101,?,?,'active','pending','2020-01-01')")->execute([$seller, $coop]);
            $profile = $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO merchant_shops (seller_id,merchant_profile_id,code,name,business_scopes,status)
                VALUES (?,?,'QA-SHOP','QA',JSON_ARRAY('rental_robot'),'active')")->execute([$seller, $profile]);
            $shop = $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO merchant_orders (order_no,seller_id,shop_id,product_id,product_name,sku_code,buyer_name,
                fulfillment_type,status,contract_no,contract_status,contract_signed_at)
                VALUES ('QA-PARTNER',?,?,501,'QA','QA','QA','rental','pending_shipment',?,'signed','2020-01-01')")
                ->execute([$seller, $shop, $input['contract']]);
        }
        $out['areas'] = $pdo->query('SELECT ref FROM service_areas WHERE market_id=1 ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $out['otherArea'] = $pdo->query('SELECT ref FROM service_areas WHERE market_id=2 ORDER BY id LIMIT 1')->fetchColumn();
    } elseif ($cn && in_array($step, ['verify', 'disable', 'enable'], true)) {
        if ($step === 'verify') {
            demand($pdo->exec("UPDATE merchant_profiles p JOIN merchant_shops s ON s.merchant_profile_id=p.id
                SET p.realname_status='approved' WHERE s.code='QA-SHOP' AND p.realname_status='pending'") === 1, 'VERIFY');
        } else {
            $pdo->prepare("UPDATE merchant_shops SET status=? WHERE code='QA-SHOP'")->execute([$step === 'disable' ? 'suspended' : 'active']);
        }
    } elseif ($step === 'withdraw') {
        $out['count'] = $pdo->exec("UPDATE admin_region_grants g JOIN admin_identity_links l ON l.subject=g.subject
            JOIN admins a ON a.id=l.admin_id SET g.revoked_at=UTC_TIMESTAMP(6)
            WHERE a.email='approver@example.invalid' AND g.revoked_at IS NULL");
    } elseif ($step === 'observe') {
        $out['marketIds'] = $pdo->query("SELECT id,market_id,status,row_version FROM ".$table." ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $out['capacities'] = $pdo->query("SELECT partner_id,market_id,partner_kind,status FROM partner_capabilities ORDER BY id")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $out['decisions'] = $pdo->query('SELECT action,version FROM partner_decisions ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['open'] = $pdo->query("SELECT market_id,review_at IS NOT NULL AS flagged FROM partner_obligations ORDER BY id")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $out['contactLeak'] = 0;
        foreach (['SELECT profile FROM '.$table,'SELECT claims FROM partner_evidence'] as $sql) {
            foreach ($pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN) as $sealed) {
                $out['contactLeak'] += (int) str_contains($sealed, $input['contact']);
            }
        }
        $out['audit'] = $pdo->query("SELECT action,result,count(*) n FROM admin_region_audits
            WHERE action LIKE 'partner.%' GROUP BY action,result ORDER BY action,result")->fetchAll(\PDO::FETCH_ASSOC);
        $out['legacy'] = $pdo->query("SELECT status,contract_status FROM merchant_orders WHERE order_no='QA-PARTNER'")
            ->fetchAll(\PDO::FETCH_ASSOC);
        $out['intents'] = (int) $pdo->query("SELECT COUNT(*) FROM cooperation_applications WHERE application_no='QA-INTENT' AND status='approved'")->fetchColumn();
        $out['otherRegistry'] = false;
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'values' => $out]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
