<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Webkul\Admin\Mail\Customer\NewCustomerNotification;
use Webkul\Core\Models\CoreConfig;
use Webkul\Customer\Models\Customer;
use Webkul\Faker\Helpers\Customer as CustomerFaker;

use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

// 补充记录原测试在 zh_CN 环境失败后的真实行为，原测试文件和断言保持不变。
function qaLegacyMessage($response, string $suffix): void
{
    $message = trans('admin::app.customers.customers.index.'.$suffix);
    expect(app()->getLocale())->toBe('zh_CN');
    expect($message)->toMatch('/\p{Han}/u');
    $response->assertOk()->assertJsonPath('message', $message);
    // 原始 JSON 使用 Unicode 转义。assertSeeText 针对原文而非解码后的 message。
    expect($response->getContent())->toContain(json_encode($message, JSON_THROW_ON_ERROR))
        ->not->toContain($message);
}

it('preserves the legacy customer creation result in Chinese', function (bool $notify) {
    Mail::fake();
    if ($notify) {
        CoreConfig::factory()->create([
            'code' => 'emails.general.notifications.emails.general.notifications.customer_account_credentials',
            'value' => 1,
        ]);
    }
    $this->loginAsAdmin();
    $payload = [
        'first_name' => '合成', 'last_name' => '客户', 'gender' => 'other',
        'email' => 'created-'.(int) $notify.'@example.invalid',
    ];
    $response = postJson(route('admin.customers.customers.store'), $payload);
    qaLegacyMessage($response, 'create.create-success');
    $this->assertDatabaseHas('customers', $payload);
    expect(Customer::query()->where('email', $payload['email'])->count())->toBe(1);
    if ($notify) {
        Mail::assertQueued(NewCustomerNotification::class, 1);
    }
})->with([false, true]);

it('returns the current internal customer view instead of the retired shop profile', function () {
    $customer = (new CustomerFaker)->factory()->create();
    $this->loginAsAdmin();
    $url = route('admin.customers.customers.view', $customer->id);
    expect($url)->not->toBe(route('shop.customers.account.profile.index'));
    get(route('admin.customers.customers.login_as_customer', $customer->id))->assertRedirect($url);
    $this->assertAuthenticatedAs($customer, 'customer');
});

it('preserves deletion of the selected synthetic customers', function () {
    $customers = (new CustomerFaker)->factory()->count(2)->create();
    $untouched = (new CustomerFaker)->factory()->create();
    $this->loginAsAdmin();
    $response = postJson(route('admin.customers.customers.mass_delete'), ['indices' => $customers->modelKeys()]);
    qaLegacyMessage($response, 'datagrid.delete-success');
    foreach ($customers as $customer) {
        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
    }
    $this->assertModelExists($untouched);
});

it('preserves status changes for only the selected synthetic customers', function () {
    $customers = (new CustomerFaker)->factory()->count(2)->create(['status' => 0]);
    $untouched = (new CustomerFaker)->factory()->create(['status' => 0]);
    $this->loginAsAdmin();
    $response = postJson(route('admin.customers.customers.mass_update'), [
        'indices' => $customers->modelKeys(), 'value' => 1,
    ]);
    qaLegacyMessage($response, 'datagrid.update-success');
    foreach ($customers as $customer) {
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'status' => 1]);
    }
    $this->assertDatabaseHas('customers', ['id' => $untouched->id, 'status' => 0]);
});
