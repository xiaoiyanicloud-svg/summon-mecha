<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionRuntime;

// 只向本区审批过的验证渠道交付密封信封。命令行、日志和网页均不返回明文验证码。
if (PHP_SAPI !== 'cli' || getenv('PC_PROCESS_ROLE', true) !== 'deploy'
    || getenv('PC_REGION_ENABLED', true) !== 'true' || getenv('PC_VERIFICATION_RELAY', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';
try {
    $app = require __DIR__.'/app.php';
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'deploy');
    $app->make(Kernel::class)->bootstrap();
    $output = $runtime->run(static function () {
        $input = json_decode(stream_get_contents(STDIN, 1025), true, 4, JSON_THROW_ON_ERROR);
        Shape::fields($input, ['market']);
        $market = app(MarketDirectory::class)->find($input['market']);
        Deployment::require($market && $market->status === 'published');
        $p = PcIdentity::policy($market);
        $key = base64_decode($p['relay_public_key'] ?? '', true);
        Deployment::require(($p['verified_delivery'] ?? null) === true && is_string($key)
            && strlen($key) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES);
        $rows = DB::table('pc_identity_challenges')->where('market_id', $market->id);
        (clone $rows)->whereNotNull('delivery')->where('expires_at', '<=', now('UTC'))->update(['delivery' => null]);
        $out = [];
        foreach ($rows->whereNotNull('delivery')->whereNull('consumed_at')->where('expires_at', '>', now('UTC'))
            ->orderBy('id')->cursor() as $row) {
            if (($p[$row->purpose] ?? null) !== true) {
                continue;
            }
            $body = json_decode(Crypt::decryptString($row->delivery), true, 6, JSON_THROW_ON_ERROR);
            Deployment::require($body['ref'] === $row->ref && hash_equals($row->proof_hash, PcIdentity::fingerprint($body['proof']))
                && hash_equals($row->target_hash, PcIdentity::fingerprint($body['email'])));
            $body += ['region' => $p['region'], 'market' => $market->code, 'expires_at' => $row->expires_at];
            $out[] = ['ref' => $row->ref, 'envelope' => base64_encode(sodium_crypto_box_seal(Shape::encode($body), $key))];
        }

        return $out;
    });
    echo json_encode($output, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "VERIFICATION_RELAY_REFUSED\n");
    exit(1);
}
