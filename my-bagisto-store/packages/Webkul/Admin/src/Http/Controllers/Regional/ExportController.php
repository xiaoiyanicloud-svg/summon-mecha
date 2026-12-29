<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Webkul\Admin\Services\Regional\AdminExports;

final class ExportController
{
    use RunsRegionalOperation;

    public function create(Request $request): JsonResponse
    {
        return $this->run($request, AdminExports::ACTION, 'POST',
            fn ($actor, $input) => AdminExports::enqueue($actor, $request, $input));
    }

    public function status(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, AdminExports::ACTION, 'GET',
            fn ($actor) => AdminExports::read($actor, $request, $ref, false));
    }

    public function file(Request $request, string $ref): Response
    {
        $file = null;
        $result = $this->run($request, AdminExports::ACTION, 'GET', static function ($actor) use ($request, $ref, &$file) {
            $file = AdminExports::read($actor, $request, $ref, true)['csv'];

            return [];
        });
        if (! $result->isSuccessful() || $file === null) {
            return $result;
        }

        return response($file, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="regional-audit.csv"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'X-Admin-Scope' => $result->headers->get('X-Admin-Scope'),
        ]);
    }
}
