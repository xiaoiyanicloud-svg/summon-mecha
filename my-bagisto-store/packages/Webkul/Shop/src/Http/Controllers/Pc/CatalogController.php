<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Catalog\PublicCatalog;

final class CatalogController
{
    use PcAction;

    public function __construct(private PublicCatalog $catalog) {}

    public function read(Request $request, string $market, ?string $ref = null): JsonResponse
    {
        $kind = match ($request->route()->getName()) {
            'region.pc.categories' => 'categories',
            'region.pc.brands' => 'brands',
            'region.pc.products' => 'products',
            'region.pc.related' => 'related',
            'region.pc.detail' => 'detail',
        };

        return $this->respond($request, fn ($code, $values) => $this->catalog->read($request, $code, $kind, $values, $ref));
    }
}
