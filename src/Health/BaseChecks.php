<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Health;

use Illuminate\Support\Str;
use Laravel\Horizon\Horizon;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\DatabaseConnectionCountCheck;
use Spatie\Health\Checks\Checks\DatabaseSizeCheck;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\EnvironmentCheck;
use Spatie\Health\Checks\Checks\HorizonCheck;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Checks\RedisCheck;
use Spatie\Health\Checks\Checks\RedisMemoryUsageCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;

/**
 * Базовый набор проверок GoCPA. Состав подстраивается под конфигурацию проекта:
 * Redis, Horizon и очереди проверяются, только если проект ими пользуется.
 *
 *     Health::checks([...BaseChecks::make(maxDatabaseGb: 50), MyCheck::new()]);
 *
 * Нужен установленный spatie/laravel-health.
 */
final class BaseChecks
{
    /**
     * @param  list<string>|null  $queues  null — из config/horizon.php, а без Horizon — очередь по умолчанию
     * @param  string|null  $expectedEnvironment  null — из GOCPASPACE_HEALTHCHECK_EXPECTED_ENV; не задан нигде — без EnvironmentCheck
     * @return list<Check>
     */
    public static function make(
        int $maxConnections = 80,
        float $maxDatabaseGb = 30.0,
        float $maxRedisMb = 1000.0,
        ?array $queues = null,
        ?string $expectedEnvironment = null,
    ): array {
        $checks = [CacheCheck::new(), DatabaseCheck::new(), ScheduleCheck::new()];

        // На остальных драйверах эти проверки бросают исключение.
        if (in_array(self::driver('database.connections', 'database.default'), ['mysql', 'mariadb', 'pgsql'], true)) {
            $checks[] = DatabaseConnectionCountCheck::new()
                ->warnWhenMoreConnectionsThan((int) floor($maxConnections * 0.875))
                ->failWhenMoreConnectionsThan($maxConnections);
            $checks[] = DatabaseSizeCheck::new()->failWhenSizeAboveGb($maxDatabaseGb);
        }

        if (self::usesRedis()) {
            $checks[] = RedisCheck::new();
            $checks[] = RedisMemoryUsageCheck::new()->failWhenAboveMb($maxRedisMb);
        }

        if (self::hasHorizon()) {
            $checks[] = HorizonCheck::new();
        }

        $queues ??= self::queues();
        if ($queues !== []) {
            $checks[] = QueueCheck::new()->onQueue($queues);
        }

        // На дев-стендах debug бывает включён намеренно.
        $checks[] = DebugModeCheck::new()->if(in_array(config('app.env'), ['production', 'staging'], true));

        $expectedEnvironment ??= config('space-healthcheck.expectedEnvironment');
        if (is_string($expectedEnvironment) && $expectedEnvironment !== '') {
            $checks[] = EnvironmentCheck::new()->expectEnvironment($expectedEnvironment);
        }

        return $checks;
    }

    /** @return list<string> */
    private static function queues(): array
    {
        $driver = self::driver('queue.connections', 'queue.default');
        if (in_array($driver, ['', 'sync', 'null', 'deferred', 'background'], true)) {
            return [];
        }

        $horizonQueues = self::hasHorizon() ? self::horizonQueues() : [];
        if ($horizonQueues !== []) {
            return $horizonQueues;
        }

        $connection = config('queue.default');
        $queue = is_string($connection) ? config("queue.connections.{$connection}.queue") : null;

        return [is_string($queue) && $queue !== '' ? $queue : 'default'];
    }

    /**
     * Очереди супервизоров текущего окружения поверх horizon.defaults.
     *
     * @return list<string>
     */
    private static function horizonQueues(): array
    {
        $defaults = config('horizon.defaults');
        $supervisors = is_array($defaults) ? $defaults : [];

        $appEnv = config('app.env');
        $environments = config('horizon.environments');
        foreach (is_array($environments) ? $environments : [] as $name => $environment) {
            // Имя окружения в Horizon может быть маской.
            if (is_array($environment) && is_string($appEnv) && Str::is((string) $name, $appEnv)) {
                $supervisors = array_replace_recursive($supervisors, $environment);
                break;
            }
        }

        $queues = [];
        foreach ($supervisors as $supervisor) {
            $queue = is_array($supervisor) ? ($supervisor['queue'] ?? []) : [];
            foreach (is_array($queue) ? $queue : [$queue] as $names) {
                if (is_string($names)) {
                    array_push($queues, ...explode(',', $names));
                }
            }
        }

        return array_values(array_unique(array_filter(array_map('trim', $queues), fn (string $name): bool => $name !== '')));
    }

    private static function usesRedis(): bool
    {
        return self::hasHorizon()
            || config('session.driver') === 'redis'
            || self::driver('cache.stores', 'cache.default') === 'redis'
            || self::driver('queue.connections', 'queue.default') === 'redis';
    }

    private static function hasHorizon(): bool
    {
        return class_exists(Horizon::class);
    }

    private static function driver(string $connections, string $default): string
    {
        $name = config($default);
        $driver = is_string($name) ? config("{$connections}.{$name}.driver") : null;

        return is_string($driver) ? $driver : '';
    }
}
