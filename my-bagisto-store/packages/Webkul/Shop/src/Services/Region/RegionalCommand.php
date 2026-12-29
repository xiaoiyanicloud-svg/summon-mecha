<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 调用方已在同一事务锁定并复核主体和资源。只保存不含凭据的回执。 */
final class RegionalCommand
{
    public static function once(Request $request, array $principal, string $operation, array $intent, callable $apply): array
    {
        Deployment::require(DB::transactionLevel() > 0 && strlen($operation) <= 80);
        $key = $request->headers->get('Idempotency-Key', '');
        RegionalFailure::check((bool) preg_match('/^[A-Za-z0-9._:-]{12,100}$/D', $key), 400, 'INVALID_REQUEST');
        $identity = [
            'principal_scope' => 'regional:'.hash('sha256', json_encode($principal, JSON_THROW_ON_ERROR)),
            'operation' => $operation, 'key_hash' => hash('sha256', $key),
        ];
        $hash = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $now = now('UTC');
        $table = DB::table('business_idempotency_keys');
        $created = (clone $table)->insertOrIgnore($identity + [
            'request_hash' => $hash, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $row = (clone $table)->where($identity)->lockForUpdate()->first();
        Deployment::require($row !== null);
        RegionalFailure::check(hash_equals($row->request_hash, $hash), 409, 'IDEMPOTENCY_CONFLICT');
        if (! $created) {
            RegionalFailure::check($row->result !== null, 409, 'STATE_CONFLICT');

            return ['replayed' => true] + json_decode($row->result, true, 16, JSON_THROW_ON_ERROR);
        }
        $result = $apply();
        Deployment::require(is_array($result) && ! array_intersect(array_keys($result), [
            'replayed', 'ticket', 'state', 'password', 'cookie', 'token', 'secret',
        ]));
        Deployment::require($table->where('id', $row->id)->update([
            'result' => json_encode($result, JSON_THROW_ON_ERROR), 'updated_at' => now('UTC'),
        ]) === 1);

        return ['replayed' => false] + $result;
    }
}
