<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneProposalService;

/** 只给区域端独立实例注入该市场已审批的版本。旧场景调用保持原始配置路径。 */
final class MarketProposal extends SceneProposalService
{
    private string $currency;
    private array $terms;
    private array $policy;

    public static function configured(object $market, array $config): self
    {
        Guard::check(($config['currency'] ?? '') === $market->currency && ($config['exponent'] ?? null) === $market->exponent
            && Shape::uuid($config['terms_ref'] ?? null) && is_string($config['text'] ?? null) && trim($config['text'])
            && ! empty($config['required_price_codes']) && is_array($config['required_price_codes']), 409, 'TERMS_MISSING');
        $service = clone app(self::class);
        $service->currency = $market->currency;
        $service->terms = ['version' => $config['terms_ref'], 'text' => $config['text']];
        $service->policy = ['version' => $config['approval_ref'], 'required_price_codes' => $config['required_price_codes']];

        return $service;
    }

    protected function commercialTerms(): array
    {
        return [$this->terms, $this->policy, null];
    }

    protected function billingCurrency(): string
    {
        return $this->currency;
    }
}
