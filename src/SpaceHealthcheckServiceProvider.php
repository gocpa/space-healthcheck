<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

use GoCPA\SpaceHealthcheck\Commands\SpaceAuditCommand;
use GoCPA\SpaceHealthcheck\Commands\SpaceDoctorCommand;
use GoCPA\SpaceHealthcheck\Commands\SpaceSendEnvironmentCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class SpaceHealthcheckServiceProvider extends PackageServiceProvider
{
    private const CHECK_PATH = 'space/check';

    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package
            ->name('space-healthcheck')
            ->hasConfigFile('space-healthcheck')
            ->hasCommands(SpaceSendEnvironmentCommand::class, SpaceDoctorCommand::class, SpaceAuditCommand::class)
            ->hasRoute('web');
    }

    public function packageBooted(): void
    {
        $this->keepCheckAvailableDuringMaintenance();
        $this->scheduleAudit();
    }

    /**
     * Запуск раз в час, а сама проверка — раз в сутки: так итог быстро появляется снова
     * после обновления пакетов и очистки кэша при деплое.
     */
    private function scheduleAudit(): void
    {
        if (! $this->app->runningInConsole() || ! config('space-healthcheck.audit')) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Минута своя у каждого стенда, чтобы не приходить в Packagist всем сразу.
            $url = config('app.url');
            $schedule->command('gocpaspace:audit --if-needed')
                ->hourlyAt(abs(crc32(is_string($url) ? $url : '') % 60))
                ->runInBackground();
        });
    }

    /**
     * Во время artisan down /space/check продолжает отвечать и сообщает об обслуживании
     * сам, иначе плановые работы не отличить от аварии.
     */
    private function keepCheckAvailableDuringMaintenance(): void
    {
        $middleware = PreventRequestsDuringMaintenance::class;

        // Laravel 11+. Анализ идёт на новом Laravel, где метод есть всегда.
        // @phpstan-ignore function.alreadyNarrowedType
        if (method_exists($middleware, 'except')) {
            $middleware::except(self::CHECK_PATH);

            return;
        }

        // В Laravel 10 исключения — только защищённое свойство; middleware проекта наследует этот класс.
        $this->app->afterResolving($middleware, function (object $instance): void {
            (function (string $path): void {
                if (property_exists($this, 'except') && is_array($this->except) && ! in_array($path, $this->except, true)) {
                    $this->except[] = $path;
                }
            })->call($instance, self::CHECK_PATH);
        });
    }
}
