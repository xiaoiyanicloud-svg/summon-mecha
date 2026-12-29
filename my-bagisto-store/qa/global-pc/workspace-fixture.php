<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$target, $pdo] = check();
    demand($target['role'] === 'schema' && $target['region'] === 'intl', 'INTERNATIONAL_FIXTURE');
    $input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $step = $argv[1] ?? '';
    $pdo->beginTransaction();
    if ($step === 'seed') {
        $owner = $pdo->query("SELECT id FROM admins WHERE email='qa-market@example.invalid'")->fetchColumn();
        demand($owner > 0 && ! $pdo->query('SELECT COUNT(*) FROM admin_identity_links')->fetchColumn(), 'NO_REAL_ADMINS');
        $pdo->prepare("INSERT INTO roles (name,permission_type,permissions) VALUES ('QA staff','custom',?)")
            ->execute([json_encode(['regional.enter', 'market.read'])]);
        $role = $pdo->lastInsertId();
        foreach (['agent' => ['test-a'], 'manager' => ['test-a', 'test-b'], 'limited' => ['test-a'], 'noaccess' => []] as $actor => $markets) {
            $pdo->prepare("INSERT INTO admins (name,email,password,role_id,status) VALUES (?,?,?,?,1)")
                ->execute(['QA '.$actor, $actor.'@example.invalid', password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 4]), $role]);
            $id = $pdo->lastInsertId();
            $subject = $input['subjects'][$actor];
            $pdo->prepare("INSERT INTO admin_identity_links (issuer,subject,admin_id,status,auth_version)
                VALUES ('qa-staff',?,?,'active',3)")->execute([$subject, $id]);
            foreach ($markets as $market) {
                $actions = $actor === 'limited' ? ['regional.enter'] : ['regional.enter', 'market.read', 'market.configure'];
                $pdo->prepare("INSERT INTO admin_region_grants
                    (ref,subject,target_region,market_key,permissions,grant_version,valid_from,approved_by)
                    VALUES (UUID(),?,'INTL',?,?,1,'2020-01-01',?)")->execute([
                    $subject, $market, json_encode(['schema' => 1, 'actions' => $actions]), $owner,
                ]);
            }
        }
    } elseif ($step === 'revoke') {
        $stmt = $pdo->prepare('UPDATE admin_region_grants SET revoked_at=UTC_TIMESTAMP(6),grant_version=grant_version+1
            WHERE subject=? AND revoked_at IS NULL');
        $stmt->execute([$input['subject']]);
        demand($stmt->rowCount() === 2, 'REVOKE');
        $pdo->prepare('UPDATE admin_identity_links SET auth_version=auth_version+1 WHERE subject=?')->execute([$input['subject']]);
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'valid' => (int) $pdo->query('SELECT COUNT(*) FROM admin_region_grants WHERE revoked_at IS NULL')->fetchColumn()]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'step' => $argv[1] ?? '', 'code' => reason($e), 'at' => $e->getLine()]);
    exit(1);
}
