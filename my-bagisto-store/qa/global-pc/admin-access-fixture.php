<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

$step = $argv[1] ?? '';
try {
    [$t, $pdo] = check();
    demand($t['role'] === 'schema' && $t['region'] === 'cn', 'FIXTURE_ROLE');
    $input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $user = 'dual@example.invalid';
    $pdo->beginTransaction();
    $counts = static fn ($name) => (int) $pdo->query('SELECT COUNT(*) FROM '.$name)->fetchColumn();
    if ($step === 'seed') {
        demand($counts('admin_identity_links') === 0 && $counts('admin_region_grants') === 0, 'EMPTY_GRANTS');
        $owner = $pdo->query("SELECT id FROM admins WHERE email='all@example.invalid' AND status=1")->fetchColumn();
        demand($owner > 0 && $pdo->exec("UPDATE admins SET name='QA all' WHERE name='QA Updated'
            AND email='all@example.invalid'") === 1, 'RESET_SYNTHETIC_NAME');
        $actions = ['dashboard', 'regional.enter', 'regional.switch'];
        $pdo->prepare("INSERT INTO roles (name,permission_type,permissions) VALUES ('QA dual','custom',?)")
            ->execute([json_encode($actions)]);
        $role = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO admins (name,email,password,role_id,status) VALUES ('QA Dual',?,?,?,1)")
            ->execute([$user, password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 4]), $role]);
        $id = $pdo->lastInsertId();
        $subject = $input['subject'];
        $pdo->prepare("INSERT INTO admin_identity_links (issuer,subject,admin_id,status,auth_version)
            VALUES ('qa-staff',?,?,'active',7)")->execute([$subject, $id]);
        foreach (['test-cn', 'test-a', 'test-b', 'unlisted'] as $market) {
            $permissions = ['schema' => 1, 'actions' => ['regional.enter', 'regional.switch', 'regional.grants.write']];
            $pdo->prepare("INSERT INTO admin_region_grants
                (ref,subject,target_region,market_key,permissions,grant_version,valid_from,expires_at,approved_by)
                VALUES (UUID(),?,?,?,?,2,'2020-01-01',?,?)")->execute([$subject,
                $market === 'test-cn' ? 'CN' : 'INTL', $market, json_encode($permissions),
                $market === 'test-b' ? '2021-01-01' : null, $owner]);
        }
    } else {
        $sql = match ($step) {
            'revoke' => "UPDATE admin_region_grants SET revoked_at=UTC_TIMESTAMP(6),grant_version=grant_version+1
                WHERE market_key='test-a' AND revoked_at IS NULL",
            'restore' => "UPDATE admin_region_grants SET revoked_at=NULL,grant_version=grant_version+1
                WHERE market_key='test-a' AND revoked_at IS NOT NULL",
            'unlink' => "UPDATE admin_identity_links SET status='disabled' WHERE status='active'",
            default => throw new \RuntimeException('FIXTURE_STEP'),
        };
        demand($pdo->exec($sql) === 1, 'ONE_LINK');
        demand($pdo->exec('UPDATE admin_identity_links SET auth_version=auth_version+1') === 1, 'VERSION');
    }
    $version = (int) $pdo->query('SELECT auth_version FROM admin_identity_links')->fetchColumn();
    $pdo->commit();
    echo json_encode(['ok' => true, 'version' => $version, 'grants' => $counts('admin_region_grants')]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'step' => $step, 'code' => reason($e), 'at' => $e->getLine()]);
    exit(1);
}
