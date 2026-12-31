<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Market\MarketCalendar;
use Webkul\Shop\Services\Market\RentalWindow;
use Webkul\Shop\Services\Pc\Orders\RentalAllocations;
use Webkul\Shop\Services\Region\RegionalFailure;
use Webkul\Shop\Services\Scenes\SceneAssetGuard;

require __DIR__.'/laravel.php';

function uid(): string
{
    return (string) Str::uuid();
}

function refusal(callable $work, string $reason): string
{
    try {
        $work();
    } catch (RegionalFailure $failure) {
        demand($failure->reason === $reason, 'EXPECTED_'.$reason.'_GOT_'.$failure->reason);
        return $reason;
    }
    throw new \RuntimeException('EXPECTED_'.$reason);
}

// Construct a historical reservation for the calendar reader. Quoting is exercised separately.
function quoteFor(array $window, string $currency): int
{
    $request = DB::table('scene_requests')->insertGetId([
        'request_no' => uid(), 'source' => 'scene', 'consent_version' => 'scene-contact-v1', 'is_test' => true,
    ]);
    $assessment = DB::table('scene_assessments')->insertGetId([
        'request_id' => $request, 'request_revision_no' => 1, 'input_hash' => str_repeat('a', 64),
        'state' => 'approved', 'checks' => '{}', 'candidate_snapshot' => '[]', 'created_by' => 1, 'created_at' => now('UTC'),
    ]);
    return DB::table('scene_quotes')->insertGetId([
        'quote_no' => uid(), 'request_id' => $request, 'request_revision_no' => 1,
        'assessment_id' => $assessment, 'version' => 1, 'state' => 'accepted', 'currency' => $currency,
        'subtotal_minor' => 0, 'discount_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0, 'deposit_minor' => 0,
        'terms_snapshot' => '{}', 'terms_hash' => str_repeat('a', 64), 'content_hash' => str_repeat('b', 64),
        'schedule' => json_encode($window, JSON_THROW_ON_ERROR), 'expires_at' => now('UTC')->addDay(), 'created_by' => 1,
    ]);
}

function insertReservation(int $resource, int $quote, array $window, array $fields = []): int
{
    return DB::table('scene_reservations')->insertGetId($fields + array_intersect_key($window, array_flip([
        'service_starts_at', 'service_ends_at', 'occupies_from', 'occupies_until',
    ])) + ['resource_id' => $resource, 'quote_id' => $quote, 'hold_group' => uid(), 'state' => 'confirmed']);
}

function seedCalendar(object $area, array $limits): array
{
    $members = [];
    $devices = [];
    for ($i = 1; $i <= 2; $i++) {
        $serial = 'PC-QA-CALENDAR-'.$i;
        $devices[] = DB::table('device_binding')->insertGetId(['did' => 'sn_'.$serial, 'sn' => $serial, 'bind_status' => 'bound']);
    }
    foreach (['robot' => $devices, 'operator' => $limits['staff_refs'], 'accessory' => $limits['parts_refs']] as $kind => $entries) {
        foreach ($entries as $i => $entry) {
            $no = 'QA-CAL-'.$kind.'-'.$i;
            $identity = hash('sha256', $no);
            DB::table('scene_resources')->insert([
                'resource_no' => $no, 'kind' => $kind, 'product_id' => $kind === 'robot' ? 501 : null,
                'binding_id' => $kind === 'robot' ? $entry : null, 'external_reference' => $no,
                'city' => $area->city_code, 'timezone' => $area->timezone, 'state' => 'ready', 'row_version' => 1,
                'created_by' => 1, 'verified_by' => 2, 'verified_at' => '2026-01-01 00:00:00',
                'verification_reference' => 'QA proof', 'verification_expires_at' => '2095-01-01 00:00:00',
                'identity_hash' => $identity, 'availability' => '[{"from":"2026-01-01 00:00:00","until":"2095-01-01 00:00:00"}]',
            ]);
            $members[] = ['resource_no' => $no, 'version' => 1, 'identity_hash' => $identity,
                'role_ref' => $kind === 'robot' ? null : $entry];
        }
    }
    return ['members' => $members, 'until' => '2094-01-01T00:00:00Z'];
}

function windows(object $market, object $area, callable $inspect): array
{
    $actual = [];
    foreach ([
        ['America/New_York', '2027-03-13', 71], ['America/New_York', '2027-11-06', 73],
        ['Asia/Shanghai', '2027-03-07', 72], ['Asia/Tokyo', '2027-03-07', 72],
        ['Asia/Shanghai', '2027-01-30', 72],
    ] as [$zone, $day, $hours]) {
        $w = RentalWindow::days($zone, $day, 3);
        $elapsed = (strtotime($w['service_ends_at'].' UTC') - strtotime($w['service_starts_at'].' UTC')) / 3600;
        demand($w['billable_days'] === 3 && $elapsed == $hours, 'CALENDAR_HOURS');
        $actual[] = ['timezone' => $zone, 'start' => $day, 'days' => $w['billable_days'], 'elapsedHours' => $elapsed,
            'endExclusive' => $w['end_exclusive']];
    }
    demand(RentalWindow::days('Asia/Shanghai', '2027-01-30', 3)['end_exclusive'] === '2027-02-02', 'CROSS_MONTH');
    refusal(fn () => RentalWindow::days('Asia/Shanghai', '2027-02-29', 3), 'INVALID_PERIOD');

    $initial = $inspect('2027-03-07', 3, 2);
    demand(count($initial['members']) === 5, 'COMPLETE_BOM');
    $w = $initial['schedule'];
    demand($w['last_on'] === '2027-03-09' && $w['end_exclusive'] === '2027-03-10', 'EXCLUSIVE_END');
    $quote = quoteFor($w, $market->currency);
    $robot = DB::table('scene_resources')->where('resource_no', 'QA-CAL-robot-0')->firstOrFail();
    $tech = DB::table('scene_resources')->where('resource_no', 'QA-CAL-operator-0')->firstOrFail();
    $booked = insertReservation($robot->id, $quote, $w, ['returned_at' => $w['service_ends_at']]);
    $people = insertReservation($tech->id, $quote, $w);
    demand($inspect('2027-03-10', 2, 2)['schedule']['end_exclusive'] === '2027-03-12', 'ADJACENT');
    $overlap = refusal(fn () => $inspect('2027-03-09', 2, 1), 'SCHEDULE_CONFLICT');

    DB::table('scene_resources')->where('id', $tech->id)->update(['buffer_before_minutes' => 30]);
    $buffer = refusal(fn () => $inspect('2027-03-10', 2, 1), 'SCHEDULE_CONFLICT');
    DB::table('scene_resources')->where('id', $tech->id)->update(['buffer_before_minutes' => 0]);
    DB::table('scene_reservations')->where('id', $people)->update(['state' => 'released']);
    $deviceOverlap = refusal(fn () => $inspect('2027-03-09', 2, 2), 'SCHEDULE_INCOMPLETE');
    demand(count($inspect('2027-03-09', 2, 1)['members']) === 4, 'ALTERNATE_ROBOT');

    $past = RentalWindow::days($area->timezone, '2026-04-01', 1);
    $late = insertReservation($robot->id, $quote, $past);
    $lateReturn = refusal(fn () => $inspect('2027-03-10', 2, 2), 'SCHEDULE_INCOMPLETE');
    DB::table('scene_reservations')->where('id', $late)->update(['returned_at' => now('UTC')]);
    demand(count($inspect('2027-03-10', 2, 2)['members']) === 5, 'CHECKED_RETURN');

    DB::table('scene_resources')->where('id', $robot->id)->update(['state' => 'maintenance']);
    $maintenance = refusal(fn () => $inspect('2027-03-10', 2, 2), 'SCHEDULE_INCOMPLETE');
    DB::table('scene_resources')->where('id', $robot->id)->update(['state' => 'ready']);
    DB::table('scene_resources')->where('id', $tech->id)->update(['availability' => '[]']);
    $shift = refusal(fn () => $inspect('2027-03-10', 2, 2), 'SCHEDULE_CONFLICT');
    DB::table('scene_resources')->where('id', $tech->id)->update(['availability' => $tech->availability]);

    // Check the existing sales/shipment path against the same physical resource.
    $active = insertReservation($robot->id, $quote, $w);
    try {
        DB::transaction(fn () => app(SceneAssetGuard::class)->forShipment($robot->binding_id, 501));
        throw new \LogicException('EXPECTED_SHIPMENT_REFUSAL');
    } catch (\RuntimeException $failure) {
        demand($failure->getCode() === 409, 'SHIPMENT_CONFLICT');
    }
    DB::table('scene_reservations')->whereIn('id', [$active, $booked, $late])->update(['state' => 'released']);
    DB::transaction(fn () => app(SceneAssetGuard::class)->forShipment($robot->binding_id, 501));
    // Leave one existing confirmed appointment for the subsequent regional pause check.
    DB::table('scene_reservations')->where('id', $people)->update(['state' => 'confirmed']);

    return compact('actual', 'overlap', 'buffer', 'deviceOverlap', 'lateReturn', 'maintenance', 'shift')
        + ['adjacent' => true, 'shipment' => [409, 200], 'selectedWhenAllReady' => count($initial['members'])];
}

function raceFixture(object $market, object $area, string $case): array
{
    $customer = DB::table('customers')->insertGetId([
        'first_name' => 'QA', 'last_name' => 'Rental', 'email' => uid().'@example.invalid', 'password' => 'fixture-only',
        'channel_id' => $market->channel_id, 'status' => 1, 'is_verified' => 1,
    ]);
    $order = DB::table('orders')->insertGetId([
        'increment_id' => 'QA-CALENDAR-'.$case, 'customer_id' => $customer, 'channel_id' => $market->channel_id,
        'status' => 'pending', 'total_qty_ordered' => 2, 'total_item_count' => 1, 'is_guest' => 0,
        'base_currency_code' => $market->currency, 'channel_currency_code' => $market->currency,
        'order_currency_code' => $market->currency,
    ]);
    $line = DB::table('order_items')->insertGetId([
        'order_id' => $order, 'product_id' => 501, 'sku' => 'QA-LINK-501', 'type' => 'simple',
        'name' => 'QA Calendar', 'qty_ordered' => 2, 'additional' => '{}',
    ]);
    $context = DB::table('pc_order_contexts')->insertGetId([
        'ref' => uid(), 'order_id' => $order, 'market_id' => $market->id, 'area_id' => $area->id,
        'source' => $market->runtime_region === 'CN' ? 'pc.cn' : 'pc.intl', 'flow' => 'rent',
        'channel_id' => $market->channel_id, 'customer_id' => $customer, 'submission_hash' => hash('sha256', uid()),
        'preview_digest' => hash('sha256', uid()), 'policy_rev' => 1, 'terms_hash' => hash('sha256', uid()),
        'currency' => $market->currency, 'exponent' => $market->currency === 'JPY' ? 0 : 2,
        'totals' => '{}', 'service_timezone' => $area->timezone, 'created_at' => now('UTC'),
    ]);
    return compact('context', 'line');
}

function compete(string $mode, array $input, object $market, array $facts): array
{
    $robot = DB::table('scene_resources')->where('resource_no', 'QA-CAL-robot-0')->firstOrFail();
    $context = DB::table('pc_order_contexts')->find($input['context']);
    $line = DB::table('order_items')->find($input['line']);
    $order = DB::table('merchant_orders')->where('order_no', 'QA-PARTNER')->first();
    $arrival = microtime(true);
    $dbThread = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    fwrite(STDERR, "ATTEMPT\n");
    fflush(STDERR);
    $step = static function () use ($mode, $input, $robot, $market, $facts, $order, $context, $line): void {
        if ($mode === 'rent') {
            $calendar = MarketCalendar::inspect($market, $facts, '2027-04-14', 2, 2);
            RentalAllocations::reserve($market, $context, $line, compact('calendar', 'facts'), $order?->id);
        } else {
            $binding = DB::table('device_binding')->where('sn', 'PC-QA-CALENDAR-1')->lockForUpdate()->firstOrFail();
            demand($binding->id === $robot->binding_id, 'BINDING');
            app(SceneAssetGuard::class)->forShipment($binding->id, 501);
            RentalAllocations::shipment((object) ['bagisto_order_id' => null, 'id' => $order?->id ?? 1], $binding->id);
            DB::table('merchant_order_devices')->insert([
                'merchant_order_id' => $order?->id ?? 1, 'binding_id' => $binding->id,
                'serial' => $binding->sn, 'occupied_serial' => $binding->sn,
            ]);
        }
        if ($input['first']) {
            // Keep the first transaction open until the second process is contending for the same device.
            fwrite(STDERR, "LOCKED\n");
            fflush(STDERR);
            demand(trim((string) fgets(STDIN)) === 'RELEASE', 'RACE_BARRIER');
        }
    };
    try {
        DB::transaction($step);
        $status = 'accepted';
    } catch (RegionalFailure $failure) {
        $status = $failure->reason;
    } catch (\RuntimeException $failure) {
        demand($failure->getCode() === 409 && str_starts_with($failure->getMessage(), 'INVALID_STATE:'), 'SHIPMENT_UNEXPECTED');
        $status = 'ASSET_OCCUPIED';
    }
    return ['operation' => $mode, 'status' => $status, 'process' => getmypid(), 'connection' => $dbThread,
        'elapsedMs' => round((microtime(true) - $arrival) * 1000)];
}

try {
    $mode = $argv[1] ?? '';
    demand(target()['role'] === ($mode === 'seed' ? 'schema' : 'app'), 'CALENDAR_QA_ROLE');
    $app = launch();
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    $input = json_decode((string) fgets(STDIN), true, 6, JSON_THROW_ON_ERROR);
    $market = DB::table('business_markets')->where('code', $input['market'])->firstOrFail();
    $marker = DB::table('region_identity')->where('id', 1)->firstOrFail();
    $market->runtime_region = $marker->region;
    $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'ref' => $input['source_ref']])->firstOrFail();
    $cap = DB::table('partner_capabilities')->find($source->capability_id);
    $area = DB::table('service_areas')->find($cap->area_id);
    $authority = json_decode($cap->limits, true, 6, JSON_THROW_ON_ERROR);
    // Match the shared capability's actual expiry and decimal-free quantity fields.
    $authority['valid_to'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($cap->valid_to.' UTC'));
    $facts = compact('source', 'cap', 'area', 'authority');
    $inspect = fn ($from, $days, $qty) => DB::transaction(fn () => MarketCalendar::inspect($market, $facts, $from, $days, $qty));
    if (in_array($mode, ['rent', 'sale', 'race-state', 'race-fixture', 'race-clean'], true)) {
        putenv('PC_RENTAL_LINKS='.json_encode(['region' => $market->runtime_region,
            'instance_tag' => $marker->instance_tag, 'approval_ref' => uid(), 'markets' => [$market->code => true]], JSON_THROW_ON_ERROR));
    }
    $data = match ($mode) {
        'seed' => DB::transaction(fn () => seedCalendar($area, $authority)),
        'verify' => windows($market, $area, $inspect),
        'disabled' => refusal(fn () => $inspect('2027-03-10', 2, 2), 'SCHEDULE_DISABLED'),
        'paused' => ['code' => refusal(fn () => $inspect('2027-03-10', 2, 2), 'SCHEDULE_CONFLICT'),
            'confirmed' => DB::table('scene_reservations')->where('state', 'confirmed')->count(),
            'activeRentals' => DB::table('pc_rental_allocations')->where('status', 'booked')->count()],
        'race-fixture' => DB::transaction(fn () => raceFixture($market, $area, $input['case'])),
        'rent', 'sale' => compete($mode, $input, $market, $facts),
        'race-state' => [
            'allocationKinds' => DB::table('pc_rental_allocations')->where(['context_id' => $input['context'], 'status' => 'booked'])
                ->orderBy('kind')->pluck('kind')->all(),
            'legacyOccupancy' => DB::table('merchant_order_devices')->where('occupied_serial', 'PC-QA-CALENDAR-1')->count(),
        ],
        'race-clean' => DB::transaction(static function () use ($input) {
            $context = DB::table('pc_order_contexts')->find($input['context']);
            if (DB::table('pc_rental_allocations')->where('context_id', $context->id)->exists()) {
                RentalAllocations::cancel($context);
            } else {
                // This row represents a synthetic shipment for the test, not a sale or actual device.
                demand(DB::table('merchant_order_devices')->where('occupied_serial', 'PC-QA-CALENDAR-1')
                    ->update(['occupied_serial' => null]) === 1, 'SALE_RECEIPT');
            }
            return true;
        }),
        default => throw new \RuntimeException('CALENDAR_QA_MODE'),
    };
    echo json_encode(['ok' => true, 'data' => $data], JSON_THROW_ON_ERROR);
} catch (\Throwable $failure) {
    reportFailure($failure, 'calendar');
}
