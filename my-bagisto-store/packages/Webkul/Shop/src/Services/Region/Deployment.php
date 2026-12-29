<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Foundation\Application;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use RuntimeException;

/** 由部署系统在进程外登记。不得从 .env、应用缓存、Cookie 或任务正文加载登记内容。 */
final readonly class Deployment
{
    private function __construct(private array $pin) {}

    public static function fromProcess(): self
    {
        $pin = json_decode((string) getenv('PC_DEPLOYMENT', true), true, 8, JSON_THROW_ON_ERROR);
        self::require(is_array($pin));
        foreach (['region', 'environment', 'release', 'schema_rev', 'role', 'host', 'database', 'user',
            'account_host', 'uuid', 'key_sha256', 'ops_host', 'probe_sha256', 'config_digest'] as $field) {
            self::require(is_string($pin[$field] ?? null) && $pin[$field] !== '');
        }
        self::require(in_array($pin['region'], ['CN', 'INTL'], true)
            && in_array($pin['role'], ['http', 'worker', 'schedule', 'import', 'export', 'report', 'deploy'], true)
            && is_int($pin['port'] ?? null) && $pin['port'] > 0 && $pin['port'] <= 65535
            && strtolower($pin['user']) !== 'root' && strtolower($pin['host']) !== 'localhost'
            && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $pin['uuid'])
            && preg_match('/^[a-f0-9]{64}$/D', $pin['probe_sha256'])
            && preg_match('/^[a-f0-9]{64}$/D', $pin['key_sha256']));
        foreach (['environment', 'release', 'schema_rev', 'user', 'database'] as $key) {
            self::require((bool) preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,63}$/D', $pin[$key]));
        }
        foreach (['host', 'ops_host', 'account_host'] as $key) {
            self::require((bool) filter_var($pin[$key], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME));
        }

        return new self($pin);
    }

    public static function require(bool $valid): void
    {
        if (! $valid) {
            throw new RuntimeException('REGION_UNAVAILABLE');
        }
    }

    public function value(string $key): string
    {
        return $this->pin[$key];
    }

    public function modules(): array
    {
        self::require($this->value('role') === 'deploy');
        $names = $this->pin['modules'] ?? [];
        self::require(is_array($names) && array_is_list($names));
        foreach ($names as $name) {
            self::require(is_string($name));
        }
        self::require(count(array_unique($names)) === count($names));

        return $names;
    }

    public function dictionary(): ?array
    {
        self::require($this->pin['role'] === 'deploy');
        $settings = $this->pin['dictionary'] ?? null;
        if ($settings !== null) {
            self::require(is_array($settings));
        }

        return $settings;
    }

    public function customerHost(): string
    {
        $host = $this->pin['pc_host'] ?? '';
        self::require(is_string($host) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && $host !== $this->pin['ops_host']);

        return $host;
    }

    public function origin(): string
    {
        $origin = $this->pin['public_origin'] ?? '';
        self::require(is_string($origin) && (
            preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)
            || ($this->pin['environment'] === 'testing' && preg_match('~^http://127\.0\.0\.1:[0-9]{4,5}$~D', $origin))
        ));

        return $origin;
    }

    /** 市场代码到本区渠道代码的受控映射。没有映射就没有可见市场。 */
    public function markets(): array
    {
        $markets = $this->pin['markets'] ?? [];
        self::require(is_array($markets));
        foreach ($markets as $market => $channel) {
            self::require(is_string($market) && preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $market)
                && $market !== 'markets' && is_string($channel) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $channel));
        }

        return $markets;
    }

    /** 精度来自部署登记，未核准的币种不得由市场记录自行开启。 */
    public function acceptsCurrency(string $currency, int $exponent): bool
    {
        $known = $this->pin['currency_exponents'] ?? [];

        return is_array($known) && preg_match('/^[A-Z]{3}$/D', $currency)
            && $exponent >= 0 && $exponent <= 6 && ($known[$currency] ?? null) === $exponent;
    }

    public function permitsFeature(string $flow, string $feature): bool
    {
        $limits = $this->pin['feature_caps'] ?? [];
        $items = is_array($limits) ? ($limits[$flow] ?? null) : null;

        return is_array($items) && array_is_list($items) && in_array($feature, $items, true);
    }

    /** 只读取本进程外部登记。目录和公开下载主机还需与独立运行配置逐项核对。 */
    public function resources(): array
    {
        $resources = $this->pin['resources'] ?? null;
        self::require(is_array($resources) && is_string($resources['root'] ?? null)
            && is_array($resources['bindings'] ?? null) && is_string($resources['download_host'] ?? null)
            && filter_var($resources['download_host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ! in_array($resources['download_host'], [$this->pin['ops_host'], $this->pin['pc_host'] ?? ''], true));

        return $resources;
    }

    public function eventAllowed(string $operation, string $market, string $purpose): bool
    {
        $grants = $this->pin['event_scopes'] ?? [];
        $allowed = $grants[$operation][$market] ?? null;

        return is_array($allowed) && array_is_list($allowed) && in_array($purpose, $allowed, true)
            && isset($this->markets()[$market]);
    }

    /** 重放由每次启动的专用进程用外部身份登记发起，禁止从消息、表单或参数绑定操作者。 */
    public function replayActor(): int
    {
        $actor = $this->pin['replay_actor'] ?? null;
        self::require($this->value('role') === 'schedule' && is_int($actor) && $actor > 0);

        return $actor;
    }

    public function httpBudget(): array
    {
        $budget = $this->pin['http_budget'] ?? null;
        self::require($this->pin['role'] === 'http' && is_array($budget)
            && is_int($budget['slots'] ?? null) && $budget['slots'] >= 1 && $budget['slots'] <= 256
            && is_int($budget['per_minute'] ?? null) && $budget['per_minute'] >= 1 && $budget['per_minute'] <= 1000000);

        return $budget;
    }

    public function stagingRecovery(): bool
    {
        self::require($this->pin['role'] === 'deploy');

        self::require(! array_key_exists('recovery_stage', $this->pin) || is_bool($this->pin['recovery_stage']));

        return $this->pin['recovery_stage'] ?? false;
    }

    public function validateSource(Application $app, string $role): void
    {
        $path = $app->getCachedConfigPath();
        clearstatcache(true, $path);
        $digest = is_file($path) ? hash_file('sha256', $path) : 'uncached';
        self::require($role === $this->pin['role'] && $digest === $this->pin['config_digest']
            && ! file_exists($app->getCachedRoutesPath()) && ! $app->resolved('db'));
    }

    /** 连接建立前校验原字段及 Laravel 合并 DB_URL 后的最终值，拒绝额外写入目标。 */
    public function connection(Application $app): array
    {
        $config = $app['config'];
        $p = $this->pin;
        $raw = $config['database.connections.mysql'];
        self::require($config['pc.region_enabled'] === true && $config['app.debug'] === false
            && $config['pc.region'] === $p['region'] && $config['pc.release'] === $p['release']
            && $config['pc.role'] === $p['role'] && $config['app.env'] === $p['environment']
            && is_string($config['app.key']) && strlen($config['app.key']) >= 32
            && hash_equals($p['key_sha256'], hash('sha256', $config['app.key']))
            && $config['database.default'] === 'mysql' && is_array($raw)
            && is_string($raw['password']) && $raw['password'] !== ''
            && (empty($raw['url']) || (is_string($raw['url']) && ! strpbrk($raw['url'], '?#'))));
        $db = (new ConfigurationUrlParser)->parseConfiguration($raw);
        foreach ([$raw, $db] as $fields) {
            self::require($fields['driver'] === 'mysql' && $fields['host'] === $p['host']
                && (string) $fields['port'] === (string) $p['port']
                && $fields['database'] === $p['database'] && $fields['username'] === $p['user']
                && $fields['password'] === $raw['password'] && empty($fields['unix_socket'])
                && empty($fields['prefix']) && ! isset($fields['read']) && ! isset($fields['write'])
                && ! array_diff(array_keys($fields['options'] ?? []), [PDO::MYSQL_ATTR_SSL_CA]));
        }
        $db['options'] = ($db['options'] ?? []) + [
            PDO::ATTR_TIMEOUT => 3, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false, PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        ];

        return $db;
    }

    public function verify(PDO $pdo): void
    {
        $p = $this->pin;
        $row = $pdo->query('SELECT DATABASE() db, CURRENT_USER() account, @@server_uuid uuid, @@port port')
            ->fetch(PDO::FETCH_ASSOC);
        self::require($row['db'] === $p['database'] && $row['account'] === $p['user'].'@'.$p['account_host']
            && $row['uuid'] === $p['uuid'] && (int) $row['port'] === $p['port']);
        $this->verifyPrivileges($pdo);
        if ($p['role'] === 'deploy') {
            return;
        }
        RegionalSchema::checkVersion($pdo, $p['schema_rev']);
        $rows = $pdo->query('SELECT id, region, instance_tag, environment, schema_rev, verified_at
            FROM region_identity LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
        self::require(count($rows) === 1 && (int) $rows[0]['id'] === 1 && $rows[0]['verified_at'] !== null
            && $rows[0]['region'] === $p['region'] && $rows[0]['instance_tag'] === $p['uuid']
            && $rows[0]['environment'] === $p['environment'] && $rows[0]['schema_rev'] === $p['schema_rev']);
    }

    private function verifyPrivileges(PDO $pdo): void
    {
        $local = $this->pin['database'];
        $quote = chr(96);
        $scope = $quote.str_replace('_', '\\_', $local).$quote.'.*';
        $installer = $this->pin['role'] === 'deploy';
        $approved = false;
        foreach ($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            self::require(! str_contains($grant, 'WITH GRANT OPTION'));
            if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
                continue;
            }
            self::require((bool) preg_match('/^GRANT ([A-Z, ]+) ON (\S+) TO /', $grant, $parts));
            if ($parts[2] === $scope) {
                $actual = explode(', ', $parts[1]);
                $expected = $installer
                    ? ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'REFERENCES', 'TRIGGER']
                    : ['SELECT'];
                sort($actual);
                sort($expected);
                self::require($actual === $expected);
                $approved = true;
                continue;
            }
            self::require(! $installer);
            $prefix = $quote.$local.$quote.'.';
            self::require(str_starts_with($parts[2], $prefix)
                && ! array_diff(explode(', ', $parts[1]), ['SELECT', 'INSERT', 'UPDATE', 'DELETE']));
            $table = strtolower(trim(substr($parts[2], strlen($prefix)), $quote));
            self::require((bool) preg_match('/^[a-z0-9_]+$/D', $table)
                && ($table !== 'region_identity' || $parts[1] === 'SELECT'));
        }
        self::require(! $installer || $approved);
    }
}
