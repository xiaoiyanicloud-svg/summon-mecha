<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use RuntimeException;

/** 仅用于区域进程。连接中断后让任务失败，由新进程重新核对身份。 */
final class RegionalDatabase extends DatabaseManager
{
    public function __construct(Application $app, private readonly array $settings, private readonly Deployment $deployment)
    {
        parent::__construct($app, $app['db.factory']);
    }

    public function connection($name = null)
    {
        Deployment::require(($name === null || $name === 'mysql') && $this->getDefaultConnection() === 'mysql');

        return parent::connection('mysql');
    }

    protected function makeConnection($name)
    {
        Deployment::require($name === 'mysql');
        $connection = $this->factory->make($this->settings, 'mysql');
        $this->deployment->verify($connection->getPdo());

        return $connection;
    }

    public function setDefaultConnection($name)
    {
        Deployment::require($name === 'mysql');
    }

    public function connectUsing(string $name, array $config, bool $force = false): never
    {
        throw new RuntimeException('REGION_UNAVAILABLE');
    }

    public function build(array $config): never
    {
        throw new RuntimeException('REGION_UNAVAILABLE');
    }

    public function reconnect($name = null): never
    {
        throw new RuntimeException('REGION_UNAVAILABLE');
    }
}
