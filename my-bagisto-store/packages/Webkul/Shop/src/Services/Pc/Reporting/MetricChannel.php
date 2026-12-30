<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use Webkul\Shop\Services\Catalog\MasterPayload;

use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 每个受众独立配置两个方向的服务密钥，签名绑定环境、方法、端点及完整正文。 */
final readonly class MetricChannel
{
    public const FEED = '/internal/region/v1/metrics/snapshots';

    private function __construct(
        public string $publisher, public string $consumer, public string $host,
        private string $environment, private string $requestKey, private string $replyKey
    ) {}

    public static function load(Deployment $pin, string $consumer): self
    {
        $config = json_decode((string) getenv('PC_METRIC_SERVICE', true), true, 5, JSON_THROW_ON_ERROR);
        $server = $pin->value('role') === 'http';
        $keys = $config['channels'][$consumer] ?? null;
        $host = $config['host'] ?? null;
        $publisher = $config['publisher'] ?? null;
        Deployment::require(in_array($consumer, ['CN', 'INTL'], true) && in_array($publisher, ['CN', 'INTL'], true)
            && $publisher !== $consumer && ($config['environment'] ?? null) === $pin->value('environment')
            && is_string($host) && preg_match('/^[a-z0-9.-]{1,120}$/D', $host)
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ($server ? ($publisher === $pin->value('region') && $host === $pin->value('ops_host'))
                : ($pin->value('role') === 'worker' && $consumer === $pin->value('region') && count($config['channels']) === 1))
            && preg_match('/^[a-f0-9]{64}$/D', $keys['request'] ?? '')
            && preg_match('/^[a-f0-9]{64}$/D', $keys['reply'] ?? '') && $keys['request'] !== $keys['reply']);
        if ($server && count($config['channels']) > 1) {
            $all = array_merge(array_column($config['channels'], 'request'), array_column($config['channels'], 'reply'));
            Deployment::require(count(array_unique($all)) === 2 * count($config['channels']));
        }

        return new self($publisher, $consumer, $host, $config['environment'], $keys['request'], $keys['reply']);
    }

    private function signature(string $path, array $command, int $time, string $nonce, ?array $reply): string
    {
        $data = ['metrics.v1', $this->environment, $this->host, $this->publisher, $this->consumer,
            'GET', $path, $time, $nonce, $command, $reply];
        return hash_hmac('sha256', MasterPayload::encode($data), hex2bin($reply === null ? $this->requestKey : $this->replyKey));
    }

    public function respond(string $path, array $command, array $auth, callable $execute): array
    {
        Guard::check($path === self::FEED);
        [$stamp, $nonce, $mac] = $auth;
        Guard::check(preg_match('/^[0-9]{10}$/D', $stamp) && abs(time() - (int) $stamp) <= 20
            && preg_match('/^[a-f0-9]{32}$/D', $nonce)
            && hash_equals($this->signature($path, $command, (int) $stamp, $nonce, null), $mac));
        $reply = $execute();

        return ['data' => $reply, 'signature' => $this->signature($path, $command, (int) $stamp, $nonce, $reply)];
    }

    public function call(string $path, array $command): array
    {
        Guard::check($path === self::FEED);
        $command['consumer'] = $this->consumer;
        $stamp = time();
        $nonce = bin2hex(random_bytes(16));
        $mac = $this->signature($path, $command, $stamp, $nonce, null);
        $packet = app(MetricTransport::class)->send($this->host, $path, $command,
            ['X-Metric-Time' => (string) $stamp, 'X-Metric-Nonce' => $nonce, 'X-Metric-Signature' => $mac]);
        Guard::check(abs(time() - $stamp) <= 20 && is_array($packet['data'] ?? null)
            && hash_equals($this->signature($path, $command, $stamp, $nonce, $packet['data']), $packet['signature'] ?? ''),
            503, 'REPLY_INVALID');

        return $packet['data'];
    }
}
