<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Http\Controllers;

use Composer\InstalledVersions;
use GoCPA\SpaceHealthcheck\Audit;
use GoCPA\SpaceHealthcheck\HealthResults;
use GoCPA\SpaceHealthcheck\Revision;
use GoCPA\SpaceHealthcheck\Runtime;
use Illuminate\Http\JsonResponse;
use OutOfBoundsException;
use PDOException;

class SpaceHealthCheckController
{
    /**
     * Выводит результат для мониторинга
     */
    public function __invoke(): JsonResponse
    {
        $result = [];
        try {
            $result['generatedAt'] = now()->timestamp;
            $result['environment'] = config('app.env');
            $result['name'] = config('app.name');
            $result['env'] = config('app.env');
            $result['debug'] = config('app.debug');
            $result['git'] = $this->getGitInfo();
            $result['composer'] = $this->getComposerInfo();
            $result += $this->getHealthInfo();
            $result['audit'] = app(Audit::class)->latest();
        } catch (\Throwable $th) {
            $result['exception'] = $th->getMessage();
        }

        // Имя ветки или текст ошибки могут быть не в UTF-8: такие байты заменяются,
        // а то, что не кодируется совсем, становится null — ответ не падает в 500.
        return new JsonResponse($result, options: JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** @return array<string, string|int|null> */
    private function getGitInfo(): array
    {
        try {
            return app(Revision::class)->run();
        } catch (\Throwable $th) {
            return [
                'exception' => $th->getMessage(),
            ];
        }
    }

    /** @return array<string,string|null> */
    private function getComposerInfo(): array
    {
        // Только то, что влияет на безопасность и работу прода, либо то, чему на проде
        // не место (debugbar, telescope). Линтеры и прочие dev-инструменты сюда не входят.
        $packages = [
            'barryvdh/laravel-debugbar',
            'fruitcake/laravel-debugbar', // новое имя barryvdh/laravel-debugbar
            'gocpa/laravel-request-time-logger',
            'gocpa/space-healthcheck',
            'gocpa/vulnerability-scanner-honeypot',
            'guzzlehttp/guzzle',
            'laravel/framework',
            'laravel/horizon',
            'laravel/telescope',
            'livewire/livewire',
            'opcodesio/log-viewer',
            'phpoffice/phpspreadsheet',
            'sentry/sentry-laravel',
            'spatie/laravel-health',
        ];

        $composerInfo = [];

        foreach ($packages as $package) {
            $composerInfo[$package] = $this->getInstalledVersion($package);
        }

        return $composerInfo;
    }

    private function getInstalledVersion(string $packageName): ?string
    {
        try {
            return InstalledVersions::getVersion($packageName);
        } catch (OutOfBoundsException) {
            return null;
        }
    }

    /**
     * spatie/laravel-health опционален, а его хранилище обычно в базе: сбой здесь
     * попадает в exception, остальные секции остаются на месте.
     *
     * @return array<string, mixed>
     */
    private function getHealthInfo(): array
    {
        $results = app(HealthResults::class);
        $info = [];
        $health = null;
        $databaseAvailable = true;

        try {
            $health = $results->latest();
            $info['health'] = $health;
        } catch (\Throwable $th) {
            $info['exception'] = $th->getMessage();
            $databaseAvailable = ! $th instanceof PDOException;
        }

        $info['healthStatus'] = $results->status($health);
        $info['runtime'] = app(Runtime::class)->run($databaseAvailable);

        return $info;
    }
}
