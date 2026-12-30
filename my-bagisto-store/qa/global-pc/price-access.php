<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Market\MarketProduct;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\PriceBook;
use Webkul\Shop\Services\Market\PricingTerms;
use Webkul\Shop\Services\Market\SupplySource;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure;

require __DIR__.'/laravel.php';

try {
    demand(target()['role'] === 'region', 'READ_ONLY');
    $app = launch();
    $runtime = RegionRuntime::attach($app, Deployment::fromProcess(), 'http');
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    $checks = json_decode(stream_get_contents(STDIN), true, 6, JSON_THROW_ON_ERROR);
    $output = $runtime->run(static function () use ($checks, $runtime) {
        $answers = [];
        foreach ($checks as $key => $check) {
            try {
                $answers[$key] = DB::transaction(static function () use ($runtime, $check) {
                    $market = PartnerRules::market($runtime, $check['market']);
                    $offer = DB::table('market_offers')->where(['market_id' => $market->id, 'ref' => $check['ref']])
                        ->sharedLock()->first();
                    RegionalFailure::check($offer !== null, 404, 'NOT_FOUND');
                    $listing = DB::table('site_listings')->where(['market_id' => $market->id, 'id' => $offer->listing_id])
                        ->sharedLock()->first();
                    $product = MarketProduct::verify($market, $listing);
                    SupplySource::offer($runtime, $market, $listing, $product, $offer);
                    $units = $check['units'] ?? 1;
                    $days = $check['days'] ?? 1;
                    $price = PriceBook::current($market, $listing, $offer, $check['tier'] ?? 'standard', null,
                        $units, $days, $check['plan'] ?? null);

                    return ['price' => $price, 'totals' => ($check['total'] ?? false) ? PricingTerms::totals($price, $units, $days) : null];
                });
            } catch (RegionalFailure $problem) {
                $answers[$key] = $problem->reason;
            }
        }
        return $answers;
    });
    echo json_encode(['ok' => true, 'checks' => $output], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, 'price');
}
