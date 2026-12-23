<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Foundation\Testing\CachedState;
use PDO;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        $this->traitsUsedByTest = array_flip(class_uses_recursive(static::class));

        if (file_exists($app->getCachedConfigPath())) {
            throw new RuntimeException(
                'ABORTED: Cached configuration detected at ['.$app->getCachedConfigPath().']. '
                .'Cached config overrides phpunit.xml and may connect tests to a live database. '
                .'Run "php artisan config:clear" before running PHPUnit.'
            );
        }

        if (isset(CachedState::$cachedConfig) &&
            isset($this->traitsUsedByTest[WithCachedConfig::class])) {
            $this->markConfigCached($app);
        }

        if (isset(CachedState::$cachedRoutes) &&
            isset($this->traitsUsedByTest[WithCachedRoutes::class])) {
            $app->booting(fn () => $this->markRoutesCached($app));
        }

        $app->make(Kernel::class)->bootstrap();

        self::assertSafeTestingDatabase($app);

        return $app;
    }

    public static function assertSafeTestingDatabase(Application $app): void
    {
        if (file_exists($app->getCachedConfigPath()) || $app->configurationIsCached()) {
            throw new RuntimeException(
                'ABORTED: Testing with cached configuration is forbidden. Run "php artisan config:clear".'
            );
        }

        if (! $app->environment('testing')) {
            throw new RuntimeException(
                'ABORTED: Unsafe test environment ['.$app->environment().']. Expected [testing].'
            );
        }

        $default = $app['config']->get('database.default');
        if ($default !== 'sqlite') {
            throw new RuntimeException(
                'ABORTED: Unsafe default database connection ['.var_export($default, true).']. Expected [sqlite].'
            );
        }

        $sqliteDatabase = $app['config']->get('database.connections.sqlite.database');
        if ($sqliteDatabase !== ':memory:') {
            throw new RuntimeException(
                'ABORTED: Unsafe sqlite database ['.var_export($sqliteDatabase, true).']. Expected [:memory:].'
            );
        }

        $connection = $app->make('db')->connection();
        $driver = $connection->getDriverName();
        $databaseName = $connection->getDatabaseName();
        $pdoDriver = $connection->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver !== 'sqlite' || $databaseName !== ':memory:' || $pdoDriver !== 'sqlite') {
            throw new RuntimeException(
                'ABORTED: Active test database connection is unsafe '
                .'(driver='.$driver.', database='.$databaseName.', pdo='.$pdoDriver.'). '
                .'Expected SQLite in-memory.'
            );
        }
    }
}
