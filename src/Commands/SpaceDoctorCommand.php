<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Commands;

use GoCPA\SpaceHealthcheck\Audit;
use GoCPA\SpaceHealthcheck\Health\TelegramNotification;
use GoCPA\SpaceHealthcheck\HealthResults;
use GoCPA\SpaceHealthcheck\Portal;
use GoCPA\SpaceHealthcheck\Revision;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Health;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[AsCommand(
    name: 'gocpaspace:doctor',
    description: 'Проверка подключения проекта к мониторингу gocpa.space',
)]
final class SpaceDoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'gocpaspace:doctor
        {--offline : Не обращаться к gocpa.space}';

    private bool $hasErrors = false;

    public function handle(): int
    {
        $this->hasErrors = false;

        $secret = $this->checkConfig();
        $this->checkRevision();

        if (class_exists(Health::class)) {
            $this->checkHealth(app(Health::class));
        } else {
            $this->problem('spatie/laravel-health', 'не установлен, портал не увидит результаты проверок');
        }

        $this->checkAudit();

        if ($secret !== '' && ! $this->option('offline')) {
            $this->checkPortal($secret);
        }

        $this->newLine();
        if ($this->hasErrors) {
            $this->error('Мониторинг подключён не полностью');

            return self::FAILURE;
        }

        $this->info('Мониторинг подключён');

        return self::SUCCESS;
    }

    private function checkConfig(): string
    {
        $secret = self::configValue('space-healthcheck.secretKey');
        $secret === ''
            ? $this->problem('Секрет', 'не задан GOCPASPACE_HEALTHCHECK_SECRET')
            : $this->ok('Секрет', 'задан');

        $projectId = self::configValue('space-healthcheck.projectId');
        $projectId === ''
            ? $this->warning('ID проекта', 'не задан GOCPASPACE_HEALTHCHECK_PROJECT_ID')
            : $this->ok('ID проекта', $projectId);

        // По app.url портал находит стенд.
        $this->ok('Адрес стенда', self::configValue('app.url').' — должен совпадать с адресом в портале');

        return $secret;
    }

    private function checkRevision(): void
    {
        try {
            $hash = app(Revision::class)->run()['hash'];
        } catch (\Throwable) {
            $hash = null;
        }

        $hash === null
            ? $this->warning('Коммит', 'не определён: нет .git/, GOCPASPACE_HEALTHCHECK_GIT_COMMIT и файла REVISION')
            : $this->ok('Коммит', $hash);
    }

    private function checkAudit(): void
    {
        $report = app(Audit::class)->latest();

        match (true) {
            $report === null => $this->warning('Аудит пакетов', 'ещё не выполнялся, см. gocpaspace:audit'),
            $report['total'] > 0 => $this->warning('Аудит пакетов', "уязвимостей: {$report['total']}"),
            default => $this->ok('Аудит пакетов', 'уязвимостей нет'),
        };
    }

    private function checkHealth(Health $health): void
    {
        try {
            $checks = $health->registeredChecks();
        } catch (\Throwable $th) {
            $this->problem('Проверки', $th->getMessage());

            return;
        }

        $checks->isEmpty()
            ? $this->problem('Проверки', 'ни одна не зарегистрирована, см. Health::checks()')
            : $this->ok('Проверки', 'зарегистрировано: '.$checks->count());

        $this->checkSchedule('health:check');
        if ($checks->contains(fn (mixed $check): bool => $check instanceof ScheduleCheck)) {
            $this->checkSchedule('health:schedule-check-heartbeat');
        }
        if ($checks->contains(fn (mixed $check): bool => $check instanceof QueueCheck)) {
            $this->checkSchedule('health:queue-check-heartbeat');
        }

        $this->checkResults();
        $this->checkTelegram();
    }

    private function checkSchedule(string $command): void
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, $command)) {
                $this->ok('Планировщик', $command);

                return;
            }
        }

        $this->problem('Планировщик', "нет команды {$command}");
    }

    private function checkResults(): void
    {
        $results = app(HealthResults::class);

        try {
            $status = $results->status($results->latest());
        } catch (\Throwable $th) {
            $this->problem('Результаты', 'хранилище недоступно: '.$th->getMessage());

            return;
        }

        match ($status['status']) {
            HealthResults::OK => $this->ok('Результаты', "обновлены {$status['ageSeconds']} с назад"),
            HealthResults::STALE => $this->problem('Результаты', "устарели ({$status['ageSeconds']} с), проверьте cron со schedule:run"),
            default => $this->problem('Результаты', 'ещё не сохранялись, проверьте cron со schedule:run'),
        };
    }

    private function checkTelegram(): void
    {
        $notifications = config('health.notifications.notifications');
        if (! config('health.notifications.enabled')
            || ! is_array($notifications)
            || ! array_key_exists(TelegramNotification::class, $notifications)) {
            return;
        }

        self::configValue('space-healthcheck.telegram.token') === '' || self::configValue('space-healthcheck.telegram.chatId') === ''
            ? $this->problem('Telegram', 'не заданы TELEGRAM_BOT_TOKEN и TELEGRAM_HEALTH_CHAT_ID')
            : $this->ok('Telegram', 'настроен, отправка не проверялась');
    }

    /**
     * Портал сначала сверяет секрет, затем проверяет тело. Этапа doctor не существует,
     * поэтому верный секрет даёт 422, а деплой в истории не появляется.
     */
    private function checkPortal(string $secret): void
    {
        try {
            $status = Portal::request($secret)
                ->post(Portal::webhookUrl(), [
                    // По адресу портал находит стенд и его ключ.
                    'app' => ['url' => self::configValue('app.url')],
                    'deploy' => ['event' => 'doctor'],
                ])
                ->status();
        } catch (\Throwable $th) {
            $this->problem('Портал', 'недоступен: '.$th->getMessage());

            return;
        }

        match (true) {
            $status === 422, $status >= 200 && $status < 300 => $this->ok('Портал', 'доступен, секрет принят'),
            $status === 404 => $this->problem('Портал', 'секрет не принят (HTTP 404)'),
            default => $this->problem('Портал', "неожиданный ответ (HTTP {$status})"),
        };
    }

    private function ok(string $label, string $text): void
    {
        $this->row('<fg=green>✔</>', $label, $text);
    }

    private function warning(string $label, string $text): void
    {
        $this->row('<fg=yellow>!</>', $label, $text);
    }

    private function problem(string $label, string $text): void
    {
        $this->hasErrors = true;
        $this->row('<fg=red>✘</>', $label, $text);
    }

    private function row(string $mark, string $label, string $text): void
    {
        $this->line("{$mark} {$label}: ".OutputFormatter::escape($text));
    }

    private static function configValue(string $key): string
    {
        $value = config($key);

        return is_scalar($value) ? (string) $value : '';
    }
}
