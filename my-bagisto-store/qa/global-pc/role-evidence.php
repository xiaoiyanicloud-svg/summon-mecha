<?php

declare(strict_types=1);

use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;
use Webkul\User\Repositories\AdminRepository;

use function Pest\Laravel\putJson;

// RoleTest 中权限类型是随机的。固定四个关键条件复现，不替换原测试。
it('records the original administrator privilege change guard', function (
    string $before,
    string $after,
    int $holders,
    bool $assigned,
    bool $allowed
) {
    $role = Role::factory()->create([
        'name' => 'QA Original', 'description' => 'QA Original Role',
        'permission_type' => $before, 'permissions' => ['dashboard'],
    ]);
    $actor = Admin::factory()->create(['role_id' => $assigned ? $role->id : 1]);
    $this->loginAsAdmin($actor);
    if ($holders === 2) {
        Admin::factory()->create(['role_id' => 1]);
    }
    expect(app(AdminRepository::class)->countAdminsWithAllAccess())->toBe($holders);
    $data = [
        'name' => 'QA Edited', 'permission_type' => $after,
        'permissions' => ['dashboard'], 'description' => 'QA Test Role',
    ];
    $response = putJson(route('admin.settings.roles.update', $role->id), $data);
    $response->assertRedirect(route('admin.settings.roles.index'));
    if ($allowed) {
        $response->assertSessionHas('success');
    } else {
        $response->assertSessionHas('error', trans('admin::app.settings.roles.being-used'));
    }
    $role->refresh();
    expect($role->permission_type)->toBe($allowed ? $after : $before);
    expect($role->name)->toBe($allowed ? 'QA Edited' : 'QA Original');
    expect(app(AdminRepository::class)->countAdminsWithAllAccess())->toBeGreaterThanOrEqual(1);
})->with([
    'sole admin editing own role' => ['all', 'custom', 1, true, false],
    'sole admin editing an unused role' => ['all', 'custom', 1, false, false],
    'another all administrator remains' => ['all', 'custom', 2, true, true],
    'editing an existing custom role' => ['custom', 'custom', 1, false, true],
]);
