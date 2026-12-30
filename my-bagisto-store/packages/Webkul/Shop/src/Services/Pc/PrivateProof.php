<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionalResources;
use Webkul\Shop\Services\Region\RegionRuntime;

final class PrivateProof
{
    private const PURPOSES = ['inquiry' => 'inquiry', 'corporate' => 'order', 'after_sale' => 'order', 'supplement' => 'request', 'installation' => 'entitlement',
        'project_service' => 'project', 'device_service' => 'device', 'acceptance' => 'project', 'project_action' => 'project'];

    public static function policy(object $market): array
    {
        $policies = json_decode((string) getenv('PC_PROOF_POLICY', true), true, 8);
        $p = $policies[$market->code] ?? null;
        if (! is_array($p) || ! Shape::uuid($p['approval_ref'] ?? null)
            || ($p['region'] ?? '') !== app(RegionRuntime::class)->region || ! is_string($p['revision'] ?? null)
            || ! preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $p['revision'])
            || ! is_int($p['max_bytes'] ?? null) || $p['max_bytes'] < 1 || $p['max_bytes'] > 1048576
            || ! is_int($p['max_count'] ?? null) || $p['max_count'] < 1 || $p['max_count'] > 20
            || ! is_int($p['days'] ?? null) || $p['days'] < 1 || $p['days'] > 365
            || ! RegionalModules::installed('pc.proofs')) {
            return [];
        }
        $enabled = [];
        foreach (self::PURPOSES as $purpose => $kind) {
            if (($p['upload'][$purpose] ?? null) === true) {
                $enabled[] = $purpose;
            }
        }

        return ['purposes' => $enabled, 'max_count' => $p['max_count'], 'max_bytes' => $p['max_bytes'], 'days' => $p['days'], 'revision' => $p['revision']];
    }

    private static function objectPath(string $key): string
    {
        Shape::valid((bool) preg_match('/^proof-[a-f0-9]{64}$/D', $key));
        $file = app(RegionalResources::class)->path('files').DIRECTORY_SEPARATOR.$key;
        Guard::check(! is_link($file), 404, 'NOT_FOUND');

        return $file;
    }

    private static function owner(Request $request, object $market, ?object $customer, string $purpose, string $ref): string
    {
        Guard::check(isset(self::PURPOSES[$purpose]) && Shape::uuid($ref), 403, 'ACTION_DENIED');
        if (in_array($purpose, ['project_service', 'device_service', 'acceptance', 'project_action'], true)) {
            Guard::check($customer !== null && RegionalModules::installed('pc.services'), 403, 'ACTION_DENIED');
            $context = CustomerRecords::market($request, in_array($purpose, ['acceptance', 'project_action'], true)
                ? 'PC_PROJECT_ACTION_MARKETS' : 'PC_SERVICE_MARKETS');
            if ($purpose === 'device_service') {
                Skills\DeviceRights::requireDevice($context, $customer->id, $ref);
            } else {
                Projects\ProjectDetails::resolve($context, $customer->id, $ref, true);
            }
            return PcIdentity::fingerprint(Shape::encode([$context->code, $purpose, $customer->id, $ref]));
        }
        if ($purpose === 'installation') {
            Guard::check($customer !== null && RegionalModules::installed('pc.packages'), 403, 'ACTION_DENIED');
            $market = CustomerRecords::market($request);
            $e = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'entitlements'),
                $market, 'entitlements', $ref, true);

            return PcIdentity::fingerprint(Shape::encode([$market->code, $purpose, $customer->id, $e->id]));
        }
        if ($purpose === 'supplement') {
            Guard::check($customer !== null && RegionalModules::installed('pc.quotes') && DB::table('pc_scene_scopes')
                ->where(['market_id' => $market->id, 'customer_id' => $customer->id, 'ref' => $ref])->sharedLock()->first());

            return PcIdentity::fingerprint(Shape::encode([$market->code, $purpose, $customer->id, $ref]));
        }
        if (self::PURPOSES[$purpose] === 'order') {
            Guard::check($customer !== null, 401, 'AUTH_REQUIRED');
            $market = CustomerRecords::market($request);
            $order = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);

            return PcIdentity::fingerprint(Shape::encode([$market->code, $purpose, $customer->id, $order->id]));
        }
        if ($purpose === 'inquiry') {
            $row = InquiryDesk::find($request, $market, $customer, $ref, true);

            return PcIdentity::fingerprint('inquiry:'.$row->ref);
        }
        throw new Guard(403, 'ACTION_DENIED');
    }

    public static function checked(Request $request, mixed $ref, string $purpose, string $owner): void
    {
        Shape::valid(Shape::uuid($ref));
        $result = self::read($request, $ref, ['purpose' => $purpose, 'owner_ref' => $owner, 'download' => '1']);
        Guard::check($result['status'] === 'clean', 403, 'SCAN_REQUIRED');
    }

    public static function upload(Request $request): array
    {
        $market = $request->attributes->get('pc.market');
        $policy = self::policy($market);
        $values = $request->request->all();
        Shape::fields($values, ['owner_ref', 'purpose']);
        $purpose = $values['purpose'];
        $owner = $values['owner_ref'];
        Guard::check(is_string($purpose) && Shape::uuid($owner) && in_array($purpose, $policy['purposes'] ?? [], true),
            403, 'FEATURE_DISABLED');
        $file = $request->file('file');
        Guard::check($file instanceof \Illuminate\Http\UploadedFile && $file->isValid() && count($request->allFiles()) === 1
            && $file->getSize() > 0 && $file->getSize() <= $policy['max_bytes'], 413, 'FILE_REJECTED');
        $type = $file->getMimeType();
        Guard::check(in_array($type, ['image/png', 'image/jpeg', 'application/pdf'], true), 415, 'FILE_REJECTED');
        $digest = hash_file('sha256', $file->getRealPath());
        $user = PcIdentity::current($request, false, true);
        $binding = self::owner($request, $market, $user, $purpose, $owner);

        return PcIdentity::once($request, $user, 'attachment.upload', [$purpose, $owner, $digest],
            static function () use ($market, $purpose, $owner, $binding, $digest, $file, $type, $policy) {
                $count = DB::table('pc_private_attachments')->where(['market_id' => $market->id,
                    'owner_ref' => $owner, 'purpose' => $purpose])->whereNull('revoked_at')
                    ->where('expires_at', '>', now('UTC'))->lockForUpdate()->pluck('id')->count();
                Guard::check($count < $policy['max_count'], 409, 'ATTACHMENT_LIMIT');
                $ref = (string) Str::uuid();
                $key = 'proof-'.bin2hex(random_bytes(32));
                $path = self::objectPath($key);
                $dest = fopen($path, 'xb');
                Guard::check($dest !== false, 503, 'STORAGE_UNAVAILABLE');
                try {
                    $bytes = fwrite($dest, $file->getContent());
                } finally {
                    fclose($dest);
                }
                Guard::check($bytes === $file->getSize() && hash_equals($digest, hash_file('sha256', $path)), 503, 'STORAGE_UNAVAILABLE');
                $now = now('UTC');
                DB::table('pc_private_attachments')->insert(['ref' => $ref, 'market_id' => $market->id,
                    'owner_type' => self::PURPOSES[$purpose], 'owner_ref' => $owner, 'subject_hash' => $binding,
                    'purpose' => $purpose, 'object_key' => $key, 'digest' => $digest, 'bytes' => $bytes, 'media_type' => $type,
                    'scan_state' => 'pending', 'policy_rev' => $policy['revision'], 'created_at' => $now, 'updated_at' => $now,
                    'expires_at' => $now->copy()->addDays($policy['days'])]);

                return ['attachment_ref' => $ref, 'status' => 'pending', 'purpose' => $purpose];
            });
    }

    public static function read(Request $request, string $ref, array $input): array
    {
        $market = $request->attributes->get('pc.market');
        $user = PcIdentity::current($request, false, true);
        $p = self::policy($market);
        Guard::check(! empty($p) && ! array_diff(array_keys($input), ['purpose', 'owner_ref', 'download'])
            && is_string($input['purpose'] ?? null) && Shape::uuid($input['owner_ref'] ?? null), 403, 'ACTION_DENIED');
        $binding = self::owner($request, $market, $user, $input['purpose'], $input['owner_ref']);
        $row = DB::table('pc_private_attachments')->where(['market_id' => $market->id, 'ref' => $ref,
            'owner_ref' => $input['owner_ref'], 'purpose' => $input['purpose'], 'policy_rev' => $p['revision']])
            ->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->sharedLock()->first();
        Guard::check($row && hash_equals($row->subject_hash, $binding), 404, 'NOT_FOUND');
        $out = ['attachment_ref' => $row->ref, 'purpose' => $row->purpose, 'status' => $row->scan_state];
        if (($input['download'] ?? '') === '1') {
            Guard::check($row->scan_state === 'clean', 403, 'SCAN_REQUIRED');
            $path = self::objectPath($row->object_key);
            Guard::check(is_file($path) && realpath($path) === $path && filesize($path) === $row->bytes, 404, 'NOT_FOUND');
            $content = file_get_contents($path);
            Guard::check(is_string($content) && hash_equals($row->digest, hash('sha256', $content)), 404, 'NOT_FOUND');
            $out += ['media_type' => $row->media_type, 'content_base64' => base64_encode($content)];
        }

        return $out;
    }

    public static function scan(): array
    {
        Guard::check(app(RegionRuntime::class)->role === 'worker' && RegionalModules::installed('pc.proofs'), 403, 'FEATURE_DISABLED');
        $scanner = config('scenes.attachment_scan_command');
        Guard::check(is_array($scanner) && array_is_list($scanner) && ! empty($scanner[0]), 503, 'SCANNER_UNAVAILABLE');
        $row = DB::table('pc_private_attachments')->where('scan_state', 'pending')->whereNull('revoked_at')
            ->where('expires_at', '>', now('UTC'))->orderBy('id')->first();
        if (! $row) {
            return ['processed' => 0];
        }
        $path = self::objectPath($row->object_key);
        $ok = false;
        if (is_file($path) && realpath($path) === $path && hash_equals($row->digest, hash_file('sha256', $path))) {
            $hidden = array_diff(array_keys(getenv()), ['PATH', 'Path', 'SystemRoot', 'TEMP', 'TMP', 'LANG']);
            $scan = new Process([...$scanner, $path], null, array_fill_keys($hidden, false));
            $scan->setTimeout(30);
            $scan->disableOutput();
            try {
                $scan->run();
                $ok = $scan->isSuccessful() && is_file($path) && ! is_link($path) && hash_equals($row->digest, hash_file('sha256', $path));
            } catch (\Throwable) {
                $ok = false;
            }
        }
        $count = DB::table('pc_private_attachments')->where(['id' => $row->id, 'market_id' => $row->market_id,
            'digest' => $row->digest, 'scan_state' => 'pending'])->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
            ->update(['scan_state' => $ok ? 'clean' : 'rejected', 'updated_at' => now('UTC')]);

        return ['processed' => $count, 'accepted' => $ok && $count === 1];
    }
}
