<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Migration\MigrationBatches;

final class MigrationController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.migration';
    private const RESOURCE = 'migration_batch';
    private const READ_MARKETS = 'PC_MIGRATION_AUDIT_MARKETS';
    private const WRITE_MARKETS = 'PC_MIGRATION_AUDIT_MARKETS';
    private const READ_ACTION = 'migration.audit';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            MigrationBatches::read($request, $a, $m, $i, $ref), $ref);
    }
}
