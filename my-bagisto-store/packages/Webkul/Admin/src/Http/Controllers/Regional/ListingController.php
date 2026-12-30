<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Market\ListingDesk;

final class ListingController
{
    use RunsRegionalOperation;

    public function index(Request $request): JsonResponse
    {
        return $this->run($request, 'listing.read', 'GET',
            fn ($actor) => ListingDesk::read($actor, $request, 'index'));
    }

    public function create(Request $request): JsonResponse
    {
        return $this->run($request, 'listing.create', 'POST',
            fn ($actor, $input) => ListingDesk::write($actor, $request, 'create', $input), 201);
    }

    public function publish(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'listing.publish', 'POST',
            fn ($actor, $input) => ListingDesk::write($actor, $request, 'publish', $input, $ref));
    }

    public function withdraw(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'listing.withdraw', 'POST',
            fn ($actor, $input) => ListingDesk::write($actor, $request, 'withdraw', $input, $ref));
    }

    public function prices(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'pricing.write', 'POST',
            fn ($actor, $input) => ListingDesk::write($actor, $request, 'price', $input, $ref));
    }

    public function offers(Request $request): JsonResponse
    {
        return $this->run($request, 'offer.read', 'GET',
            fn ($actor) => ListingDesk::read($actor, $request, 'offers'));
    }

    public function attach(Request $request): JsonResponse
    {
        return $this->run($request, 'offer.create', 'POST',
            fn ($actor, $input) => ListingDesk::write($actor, $request, 'attach', $input), 201);
    }
}
