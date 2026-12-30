<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Catalog\CatalogPublication;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\User\Models\Admin;

/** 录入单项核对过的译文或仓源。原件外置，独立于公开侧与浏览器的上架申请。 */
final class MarketIntake
{
    private const ACTIONS = ['localize' => 'listing.localize', 'source' => 'offer.source',
        'stop_source' => 'offer.stop', 'stop_locale' => 'listing.stop',
        'web_publish' => 'listing.publish', 'web_revoke' => 'listing.withdraw',
        'calendar' => 'resource.bind', 'prepare_price' => 'pricing.prepare', 'stop_price' => 'pricing.stop'];

    public static function apply(Deployment $pin, string $json): array
    {
        Guard::check(strlen($json) <= 16384 && hash_equals((string) getenv('PC_MARKET_INPUT_SHA256', true), hash('sha256', $json)));
        $here = AdminInstallation::forMarketRecords($pin);
        $market = $here->markets[$here->region][0];
        $input = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        Shape::fields($input, ['mode', 'market', 'region', 'subject', 'ref', 'data']);
        $mode = $input['mode'];
        Guard::check(is_string($mode) && isset(self::ACTIONS[$mode]) && $input['market'] === $market
            && $input['region'] === $here->region && Shape::uuid($input['subject']) && Shape::uuid($input['ref'])
            && is_array($input['data']) && getenv('PC_MARKET_'.strtoupper($mode), true) === 'true');

        return DB::transaction(static function () use ($here, $market, $input, $mode) {
            $link = DB::table('admin_identity_links')->where('subject', $input['subject'])->lockForUpdate()->first();
            $admin = $link ? Admin::query()->whereKey($link->admin_id)->lockForUpdate()->first() : null;
            if ($admin) {
                $admin->setRelation('role', $admin->role()->lockForUpdate()->first());
            }
            $actor = $admin ? AdminAccess::resolve($here, $admin) : null;
            $action = self::ACTIONS[$mode];
            Guard::check($actor && $actor->subject === $input['subject'] && $actor->allows($here->region, $market, $action));
            $scope = [$here->region, $market, $actor->subject];
            $command = new Request();
            $command->headers->set('Idempotency-Key', $input['ref']);

            return RegionalCommand::once($command, $scope, $action, $input, static function () use ($actor, $market, $input, $mode, $action) {
                $row = PartnerRules::market($actor->installation, $market);
                $data = $input['data'];
                if (in_array($mode, ['web_publish', 'web_revoke'], true)) {
                    $result = CatalogPublication::apply($actor, $row, $data, $mode === 'web_revoke', $input['ref']);
                } elseif ($mode === 'calendar') {
                    $result = MarketCalendar::register($actor, $row, $data);
                } elseif (in_array($mode, ['prepare_price', 'stop_price'], true)) {
                    $result = PriceBook::record($actor, $row, $mode, $data);
                } elseif (str_starts_with($mode, 'stop_')) {
                    Shape::fields($data, ['ref']);
                    Shape::valid(Shape::uuid($data['ref']));
                    $table = $mode === 'stop_source' ? 'market_supply_sources' : 'catalog_localizations';
                    $changed = DB::table($table)->where(['market_id' => $row->id, 'ref' => $data['ref'], 'status' => 'approved'])
                        ->update(['status' => 'revoked']);
                    Guard::check($changed === 1, 404, 'NOT_FOUND');
                    $result = ['ref' => $data['ref'], 'status' => 'revoked'];
                } else {
                    Shape::valid(Shape::uuid($data['product_ref'] ?? null));
                    $product = MarketProduct::load($row, $data['product_ref'], true);
                    $result = $mode === 'localize' ? MarketProduct::submit($row, $product, $data, $actor->adminId)
                        : SupplySource::submit($actor->installation, $row, $product, $data, $actor->adminId);
                }
                AdminAudit::append($actor->subject, $market, $action, 'listing_record', $result['ref'] ?? $input['ref'], 'success', null, (string) Str::uuid());

                return $result;
            });
        }, 3);
    }
}
