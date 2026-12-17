<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

/** Состояние самого приложения. Что узнать не удалось — null, остальные поля на месте. */
final class Runtime
{
    /**
     * @param  bool  $withDatabase  false — база заведомо недоступна, второй раз таймаут не ждём
     * @return array{php: string, laravel: string, maintenance: ?bool, configCached: ?bool, pendingMigrations: ?int}
     */
    public function run(bool $withDatabase = true): array
    {
        return [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'maintenance' => $this->isDownForMaintenance(),
            'configCached' => $this->isConfigCached(),
            'pendingMigrations' => $withDatabase ? $this->countPendingMigrations() : null,
        ];
    }

    /** null — например, недоступен cache-драйвер режима обслуживания. */
    public function isDownForMaintenance(): ?bool
    {
        try {
            return app()->isDownForMaintenance();
        } catch (\Throwable) {
            return null;
        }
    }

    private function isConfigCached(): ?bool
    {
        try {
            return app()->configurationIsCached();
        } catch (\Throwable) {
            return null;
        }
    }

    private function countPendingMigrations(): ?int
    {
        try {
            $migrator = app('migrator');
            if (! $migrator->repositoryExists()) {
                return null;
            }

            $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));

            return count(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
        } catch (\Throwable) {
            return null;
        }
    }
}
