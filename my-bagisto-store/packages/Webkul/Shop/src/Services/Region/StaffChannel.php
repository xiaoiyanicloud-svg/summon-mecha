<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Throwable;

/** 方向独立的服务密钥，不与 APP_KEY、数据库账号、探针、用户令牌或浏览器共享。 */
final readonly class StaffChannel
{
    public const EXCHANGE = '/internal/region/v1/admin/exchange';

    public const REVOKE = '/internal/region/v1/admin/revoke';

    private function __construct(private array $config) {}

    public static function load(Deployment $pin): self
    {
        $c = json_decode((string) getenv('PC_ADMIN_SERVICE', true), true, 6, JSON_THROW_ON_ERROR);
        Deployment::require(is_array($c) && ($c['region'] ?? null) === $pin->value('region')
            && ($c['environment'] ?? null) === $pin->value('environment') && ($c['host'] ?? null) === $pin->value('ops_host')
            && is_string($c['peer'] ?? null) && $c['peer'] !== $c['host']
            && preg_match('/^[a-z0-9.-]{1,120}$/D', $c['peer']) && filter_var($c['peer'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && preg_match('/^[a-f0-9]{64}$/D', $c['send'] ?? '') && preg_match('/^[a-f0-9]{64}$/D', $c['receive'] ?? '')
            && $c['send'] !== $c['receive']);

        return new self($c);
    }

    private function seal(string $purpose, string $from, string $to, array $payload): array
    {
        $data = json_encode([$purpose, $this->config['environment'], $from, $to, time(), $payload], JSON_THROW_ON_ERROR);
        Deployment::require(strlen($data) < 4096);

        return ['data' => $data, 'mac' => hash_hmac('sha256', $data, hex2bin($this->config['send']))];
    }

    private function open(string $purpose, array $packet): array
    {
        $body = $packet['data'] ?? null;
        RegionalFailure::check(count($packet) === 2 && is_string($body) && strlen($body) < 4096
            && is_string($packet['mac'] ?? null)
            && hash_equals(hash_hmac('sha256', $body, hex2bin($this->config['receive'])), $packet['mac']));
        $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        RegionalFailure::check(($data[0] ?? '') === $purpose && $data[1] === $this->config['environment']
            && $data[2] === $this->config['peer'] && $data[3] === $this->config['host']
            && is_int($data[4]) && abs(time() - $data[4]) <= 15 && is_array($data[5]));

        return $data[5];
    }

    public function call(string $path, array $command): array
    {
        Deployment::require(in_array($path, [self::EXCHANGE, self::REVOKE], true));
        $command['nonce'] = bin2hex(random_bytes(16));
        $packet = $this->seal($path, $this->config['host'], $this->config['peer'], $command);
        try {
            $response = app(StaffTransport::class)->post('https://'.$this->config['peer'].$path, $packet);
            $answer = $this->open($path.'#'.$packet['mac'], $response);
        } catch (Throwable) {
            throw new RegionalFailure(503, 'DEPENDENCY_UNAVAILABLE');
        }
        RegionalFailure::check(($answer['ok'] ?? false) === true && is_array($answer['data'] ?? null));

        return $answer['data'];
    }

    public function serve(string $path, array $packet, callable $run): array
    {
        Deployment::require(in_array($path, [self::EXCHANGE, self::REVOKE], true));
        $command = $this->open($path, $packet);
        RegionalFailure::check((bool) preg_match('/^[a-f0-9]{32}$/D', $command['nonce'] ?? ''));
        unset($command['nonce']);
        try {
            $answer = ['ok' => true, 'data' => $run($command)];
        } catch (RegionalFailure) {
            $answer = ['ok' => false];
        }

        return $this->seal($path.'#'.$packet['mac'], $this->config['host'], $this->config['peer'], $answer);
    }
}
