<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 受控配置只在本区加载，后台只按批准的引用登记。账户指纹不包含任何密钥。 */
final class PaymentAccount
{
    public static function configuration(object $market, string $ref): array
    {
        $config = json_decode((string) getenv('PC_INTL_SIGNATORIES', true), true, 12);
        $p = $config[$market->code][$ref] ?? null;
        Guard::check($market->runtime_region === 'INTL' && Shape::uuid($ref) && is_array($p)
            && ($p['region'] ?? null) === 'INTL' && ($p['currency'] ?? null) === $market->currency
            && Shape::uuid($p['legal_ref'] ?? null) && Shape::uuid($p['approval_ref'] ?? null)
            && is_string($p['beneficiary'] ?? null) && trim($p['beneficiary']) !== '' && mb_strlen($p['beneficiary']) <= 160
            && preg_match('/^[a-z][a-z0-9_.-]{2,39}$/D', (string) ($p['provider'] ?? ''))
            && preg_match('/^intl\.[a-z0-9_.-]{3,150}$/D', (string) ($p['credentials_ref'] ?? ''))
            && is_array($p['methods'] ?? null) && array_is_list($p['methods']) && $p['methods'], 409, 'ACCOUNT_INELIGIBLE');
        foreach ($p['methods'] as $method) {
            Shape::valid(is_string($method) && preg_match('/^[a-z][a-z0-9_-]{1,39}$/D', $method)
                && ($method === 'corporate') === ($p['provider'] === 'bank'));
        }
        if ($p['provider'] === 'bank') {
            Shape::valid(is_string($p['bank_name'] ?? null) && trim($p['bank_name']) && mb_strlen($p['bank_name']) <= 120
                && is_string($p['account_no'] ?? null) && preg_match('/^[A-Za-z0-9 -]{5,64}$/D', $p['account_no']));
            $identity = strtoupper(str_replace([' ', '-'], '', $p['account_no']));
        } else {
            Shape::valid(is_string($p['merchant'] ?? null) && preg_match('/^[a-zA-Z0-9_.:-]{3,100}$/D', $p['merchant']));
            $identity = $p['merchant'];
        }
        $p['merchant_digest'] = Shape::digest([$p['provider'], $identity]);

        return $p;
    }

    public static function audit(AdminAccess $actor, object $market, string $ref, string $action, array $input): void
    {
        Shape::valid(Shape::uuid($input['evidence_ref'] ?? null) && is_string($input['reason'] ?? null)
            && trim($input['reason']) !== '' && mb_strlen($input['reason']) <= 1000);
        DB::table('pc_finance_reviews')->insert(['ref' => (string) Str::uuid(), 'market_id' => $market->id,
            'target_ref' => $ref, 'action' => $action, 'actor_id' => $actor->adminId,
            'evidence_ref' => $input['evidence_ref'], 'reason' => Crypt::encryptString($input['reason']), 'created_at' => now('UTC')]);
    }

    public static function manage(AdminAccess $actor, object $market, ?string $ref, array $input): array
    {
        if ($ref === null) {
            Shape::fields($input, ['account_ref', 'evidence_ref', 'reason']);
            Shape::valid(Shape::uuid($input['account_ref']));
            $ref = $input['account_ref'];
            $p = self::configuration($market, $ref);
            $end = PartnerRules::date($p['valid_until'] ?? null);
            Guard::check($end > PartnerRules::now() && ! DB::table('market_payment_accounts')->where('account_ref', $ref)
                ->orWhere(fn ($query) => $query->where('provider', $p['provider'])
                    ->where('merchant_digest', $p['merchant_digest']))->lockForUpdate()->first(),
                409, 'ACCOUNT_UNAVAILABLE');
            DB::table('market_payment_accounts')->insert(['account_ref' => $ref, 'market_id' => $market->id,
                'provider' => $p['provider'], 'merchant_digest' => $p['merchant_digest'], 'beneficiary' => $p['beneficiary'],
                'legal_ref' => $p['legal_ref'], 'credentials_ref' => $p['credentials_ref'], 'approval_ref' => $p['approval_ref'],
                'currencies' => Shape::encode([$p['currency']]), 'methods' => Shape::encode($p['methods']),
                'valid_until' => $end, 'state' => 'submitted', 'recorded_by' => $actor->adminId,
                'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            self::audit($actor, $market, $ref, 'account.submit', $input);

            return ['ref' => $ref, 'status' => 'submitted', 'version' => 1];
        }
        Shape::fields($input, ['version', 'decision', 'evidence_ref', 'reason']);
        $decision = $input['decision'];
        Shape::valid(in_array($decision, ['approve', 'reject', 'pause'], true));
        $account = DB::table('market_payment_accounts')->where(['market_id' => $market->id, 'account_ref' => $ref])
            ->lockForUpdate()->first();
        Guard::check($account && $account->version === $input['version']
            && ($decision === 'pause' ? $account->state === 'approved' : $account->state === 'submitted'), 409, 'VERSION_CONFLICT');
        $values = ['accept_new' => false, 'version' => $account->version + 1, 'updated_at' => now('UTC')];
        if ($decision === 'pause') {
            $values['state'] = 'paused';
        } else {
            Guard::check($account->recorded_by !== $actor->adminId);
            $values['reviewed_by'] = $actor->adminId;
            $values['state'] = 'rejected';
            if ($decision === 'approve') {
                self::bound($market, $account);
                Guard::check($account->valid_until > PartnerRules::now(), 409, 'ACCOUNT_UNAVAILABLE');
                $values['state'] = 'approved';
                $values['accept_new'] = true;
                $values['accept_callbacks'] = $account->provider !== 'bank';
            }
        }
        self::audit($actor, $market, $ref, 'account.'.$decision, $input);
        DB::table('market_payment_accounts')->where('id', $account->id)->update($values);

        return ['ref' => $ref, 'status' => $values['state'], 'version' => $values['version']];
    }

    public static function bound(object $market, object $account): array
    {
        $p = self::configuration($market, $account->account_ref);
        foreach (['provider', 'credentials_ref', 'merchant_digest', 'beneficiary', 'legal_ref', 'approval_ref'] as $field) {
            Guard::check($account->$field === $p[$field], 409, 'ACCOUNT_MISMATCH');
        }
        Guard::check($account->market_id === $market->id && PartnerRules::iso($account->valid_until) === $p['valid_until']
            && json_decode($account->methods, true, 4, JSON_THROW_ON_ERROR) === $p['methods']
            && json_decode($account->currencies, true, 4, JSON_THROW_ON_ERROR) === [$market->currency], 409, 'ACCOUNT_MISMATCH');

        return $p;
    }

    public static function open(object $market, object $account): bool
    {
        $p = self::bound($market, $account);
        if (($p['start'] ?? false) !== true) {
            return false;
        }
        if ($account->provider === 'bank') {
            return in_array($market->code, explode(',', (string) getenv('PC_BANK_NOTICE_MARKETS', true)), true);
        }

        return GatewayTransport::enabled($market, $account);
    }

    public static function resolve(object $market, object $contract, string $method, bool $new): object
    {
        $terms = $contract->methods[$method] ?? null;
        Guard::check($terms !== null, 409, 'PAYMENT_UNAVAILABLE');
        $account = DB::table('market_payment_accounts')->where(['market_id' => $market->id, 'account_ref' => $terms['account_ref'],
            'legal_ref' => $contract->payee_ref, 'approval_ref' => $terms['approval_ref'], 'provider' => $terms['provider'],
            'merchant_digest' => $terms['merchant_digest'], 'beneficiary' => $terms['payee']])->sharedLock()->first();
        Guard::check($account && $account->recorded_by !== $account->reviewed_by && $account->reviewed_by
            && in_array($account->state, ['approved', 'paused'], true), 409, 'ACCOUNT_MISMATCH');
        $p = self::bound($market, $account);
        Guard::check(in_array($method, $p['methods'], true) && (! $new || ($account->state === 'approved'
            && $account->accept_new && $account->version === $terms['version'] && self::open($market, $account)
            && $account->valid_until > PartnerRules::now())), 409, 'PAYMENT_UNAVAILABLE');

        return $account;
    }
}
