<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Facade;
use LogicException;

/** 进程持有固定身份，每个请求或任务仅在回调执行期间保留主体。 */
final class RegionRuntime
{
    private bool $active = false;

    private ?string $principal = null;

    private ?array $installedMigrations = null;

    private function __construct(
        private readonly Application $app,
        public readonly string $region,
        public readonly string $role,
        public readonly string $release,
        public readonly string $schema,
    ) {}

    public static function attach(Application $app, Deployment $deployment, string $role): self
    {
        Deployment::require(! $app->hasBeenBootstrapped() && ! $app->bound(self::class));
        $runtime = new self($app, $deployment->value('region'), $role,
            $deployment->value('release'), $deployment->value('schema_rev'));
        $app->beforeBootstrapping(LoadConfiguration::class, static function () use ($deployment, $role, $app) {
            $deployment->validateSource($app, $role);
        });
        $app->afterBootstrapping(LoadConfiguration::class, static function () use ($deployment, $app) {
            $settings = $deployment->connection($app);
            RegionalResources::configure($app, $deployment);
            $app['config']->set('database.connections', ['mysql' => $settings]);
            $app->extend('db', static fn () => new RegionalDatabase($app, $settings, $deployment));
        });
        $app->beforeBootstrapping(BootProviders::class, static function () use ($app) {
            Deployment::require($app['db'] instanceof RegionalDatabase);
            $app['db']->connection()->getPdo();
        });
        $app->instance(Deployment::class, $deployment);
        $app->instance(self::class, $runtime);

        return $runtime;
    }

    public function run(callable $work): mixed
    {
        if ($this->active || ! $this->app->isBooted()) {
            throw new LogicException('INVALID_REGION_SCOPE');
        }
        $this->active = true;
        try {
            return $work($this);
        } finally {
            $this->principal = null;
            $this->installedMigrations = null;
            $this->active = false;
            if ($this->app->resolved('auth')) {
                $this->app['auth']->forgetGuards();
            }
            $this->app->forgetScopedInstances();
            Facade::clearResolvedInstance('request');
        }
    }

    public function identify(string $principal): void
    {
        if (! $this->active || $this->principal !== null || $principal === '') {
            throw new LogicException('INVALID_REGION_PRINCIPAL');
        }
        $this->principal = $principal;
    }

    public function principal(): ?string
    {
        return $this->principal;
    }

    public function installedMigrations(callable $loader): ?array
    {
        if (! $this->active || $this->role === 'deploy') {
            return null;
        }

        return $this->installedMigrations ??= $loader();
    }

    public function clearInstalledMigrations(): void
    {
        $this->installedMigrations = null;
    }
}
