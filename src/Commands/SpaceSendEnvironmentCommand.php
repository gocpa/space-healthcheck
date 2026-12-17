<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Commands;

use GoCPA\SpaceHealthcheck\Audit;
use GoCPA\SpaceHealthcheck\Portal;
use GoCPA\SpaceHealthcheck\Revision;
use GoCPA\SpaceHealthcheck\Runtime;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(
    name: 'gocpaspace:send-environment',
    description: 'Отправка текущего стенда в gocpa.space',
)]
final class SpaceSendEnvironmentCommand extends Command
{
    public const DEFAULT_WEBHOOK_URL = Portal::DEFAULT_WEBHOOK_URL;

    /** Этапы деплоя; без --event команда сообщает о завершённом деплое, как раньше. */
    public const EVENTS = ['started', 'finished', 'failed'];

    /** Всего попыток отправки, включая первую. */
    private const ATTEMPTS = 3;

    private const RETRY_DELAY_MS = 2000;

    private const MESSAGE_LIMIT = 2000;

    private const MIGRATIONS_LIMIT = 100;

    /** Отчёт о деплое ждёт аудит не дольше этого. */
    private const AUDIT_TIMEOUT = 5;

    /** @var string */
    protected $signature = 'gocpaspace:send-environment
        {--event=finished : Этап деплоя: started, finished или failed}
        {--deploy-id= : Идентификатор запуска, общий для started/finished/failed одного деплоя}
        {--by= : Кто запустил деплой}
        {--message= : Пояснение к этапу, обычно текст ошибки при failed (до 2000 символов)}';

    public function handle(): int
    {
        $event = $this->option('event');
        if (! is_string($event) || ! in_array($event, self::EVENTS, true)) {
            $this->error(sprintf(
                '❌ Неизвестный этап деплоя «%s», допустимые значения --event: %s',
                is_string($event) ? $event : '',
                implode(', ', self::EVENTS),
            ));

            return Command::FAILURE;
        }

        $this->components->info(sprintf('Отправка данных стенда в gocpa.space (этап: %s)', $event));

        try {
            if (! $this->sendEnvironmentPayload($event)) {
                return Command::FAILURE;
            }

            $this->info('✅ Данные успешно отправлены в gocpa.space');
            $this->newLine();
        } catch (\Throwable $e) {
            $this->error('❌ Ошибка при отправке данных: '.$e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    protected function sendEnvironmentPayload(string $event): bool
    {
        if (! $secretKey = self::configString('space-healthcheck.secretKey')) {
            $this->warn('⚠️ Переменная GOCPASPACE_HEALTHCHECK_SECRET не найдена в .env');

            return false;
        }

        if ($event === 'finished') {
            $this->refreshAudit();
        }

        // Тело собирается один раз, до retry(), — во всех попытках уходит одно и то же.
        $payload = $this->buildPayload($event, now()->getTimestamp());

        $response = Portal::request($secretKey)
            // Позиционные аргументы — сигнатура retry(int, int, callable, bool)
            // совпадает во всём диапазоне Laravel 10–13.
            ->retry(self::ATTEMPTS, self::RETRY_DELAY_MS, fn (\Throwable $e): bool => self::shouldRetry($e), true)
            ->post(Portal::webhookUrl(), $payload)
            ->throw();

        // throw() срабатывает только на 4xx и 5xx.
        if ($response->redirect()) {
            throw new RuntimeException(sprintf('вебхук ответил редиректом (HTTP %d), данные не приняты', $response->status()));
        }

        return true;
    }

    /**
     * optimize:clear при деплое очищает кэш вместе с итогом аудита, и без этого
     * /space/check отдавал бы audit: null до следующего запуска планировщика.
     * Сбой аудита отправке отчёта не мешает.
     */
    private function refreshAudit(): void
    {
        if (! config('space-healthcheck.audit')) {
            return;
        }

        try {
            $audit = app(Audit::class);
            if (! $audit->isFresh()) {
                $audit->run(self::AUDIT_TIMEOUT);
            }
        } catch (\Throwable $th) {
            $this->warn('⚠️ Не удалось проверить пакеты на уязвимости: '.$th->getMessage());
        }
    }

    /**
     * Повторяем только то, что может пройти со второго раза: обрыв соединения,
     * 5xx и 429. Остальные 4xx не повторяем — 404 означает неверный секрет.
     */
    private static function shouldRetry(\Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    /** @return array<string, mixed> */
    protected function buildPayload(string $event, int $sentAt): array
    {
        return self::toValidUtf8([
            // Порядок и ключи старых секций не менять — их читает портал.
            'app' => $this->section(fn (): array => $this->getAppInfo()),
            'mail' => $this->section(fn (): array => $this->getMailInfo()),
            'database' => $this->section(fn (): array => $this->getDatabaseInfo()),
            'queue' => $this->section(fn (): array => $this->getQueueInfo()),
            'space-healthcheck' => $this->section(fn (): array => $this->getHealthcheckInfo()),
            'cloud' => $this->section(fn (): array => $this->getCloudInfo()),
            'git' => $this->getGitInfo(),
            'deploy' => $this->getDeployInfo($event, $sentAt),
            'migrations' => $this->getMigrationsInfo(),
            'runtime' => $this->section(fn (): array => app(Runtime::class)->run()),
        ]);
    }

    /**
     * Нестандартный конфиг портит одну секцию, а не отправку целиком:
     * отчёт о деплое важнее полноты снимка.
     *
     * @param  \Closure(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    private function section(\Closure $build): array
    {
        try {
            return $build();
        } catch (\Throwable $th) {
            return ['exception' => $th->getMessage()];
        }
    }

    /**
     * HTTP-клиент не кодирует в JSON строки не в UTF-8 (имя ветки, текст ошибки),
     * поэтому такие байты заменяются заранее.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function toValidUtf8(array $payload): array
    {
        $json = (string) json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        /** @var array<string, mixed> */
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Та же форма, что в /space/check: без .git/ — текст ошибки, отправка не падает.
     *
     * @return array<string, string|int|null>
     */
    protected function getGitInfo(): array
    {
        try {
            return app(Revision::class)->run();
        } catch (\Throwable $th) {
            return ['exception' => $th->getMessage()];
        }
    }

    /**
     * @return array{event: string, id: ?string, by: ?string, message: ?string, maintenance: ?bool, sentAt: int}
     */
    protected function getDeployInfo(string $event, int $sentAt): array
    {
        $message = $this->stringOption('message');

        return [
            'event' => $event,
            'id' => $this->stringOption('deploy-id'),
            // Инициатора не угадываем: владелец процесса — не тот, кто запустил деплой.
            'by' => $this->stringOption('by'),
            'message' => $message !== null ? mb_substr($message, 0, self::MESSAGE_LIMIT) : null,
            'maintenance' => app(Runtime::class)->isDownForMaintenance(),
            'sentAt' => $sentAt,
        ];
    }

    /**
     * Миграции последнего batch основного подключения. Свежий ли это batch,
     * решает портал, сравнивая номер с прошлым деплоем.
     *
     * @return array{batch: ?int, items: list<string>}|array{exception: string}
     */
    protected function getMigrationsInfo(): array
    {
        try {
            $table = self::migrationsTable();
            $batch = DB::connection()->table($table)->max('batch');

            if (! is_numeric($batch)) {
                return ['batch' => null, 'items' => []];
            }

            $batch = (int) $batch;
            $items = DB::connection()->table($table)
                ->where('batch', $batch)
                ->orderBy('migration')
                ->limit(self::MIGRATIONS_LIMIT)
                ->pluck('migration')
                ->all();

            return [
                'batch' => $batch,
                'items' => array_values(array_filter($items, 'is_string')),
            ];
        } catch (\Throwable $th) {
            return ['exception' => $th->getMessage()];
        }
    }

    /** В Laravel 10 database.migrations — строка, в 11+ — массив с ключом table. */
    private static function migrationsTable(): string
    {
        $config = config('database.migrations');
        if (is_array($config)) {
            $config = $config['table'] ?? null;
        }

        return is_string($config) && $config !== '' ? $config : 'migrations';
    }

    /** Пустое значение опции равносильно её отсутствию. */
    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @return array{name: string, env: string, url: string, timezone: string} */
    protected function getAppInfo(): array
    {
        return [
            'name' => self::configString('app.name'),
            'env' => self::configString('app.env'),
            'url' => self::configString('app.url'),
            'timezone' => self::configString('app.timezone'),
        ];
    }

    /** @return array{type: string, database: array<string, string>, redis: array<string, string>} */
    protected function getDatabaseInfo(): array
    {
        $defaultDb = self::configString('database.default');
        $databases = self::configArray('database.connections');

        $database = [];
        $connection = $databases[$defaultDb] ?? null;
        if (is_array($connection)) {
            $url = self::toText($connection['url'] ?? null);
            $connection = self::resolveConnection($connection);

            $database['url'] = self::maskUrlPassword($url);
            $database['host'] = self::toText($connection['host'] ?? null);
            $database['port'] = self::toText($connection['port'] ?? null);
            $database['database'] = self::toText($connection['database'] ?? null);
            $database['username'] = self::toText($connection['username'] ?? null);
        }

        return [
            'type' => $defaultDb,
            'database' => $database,
            'redis' => [
                'client' => self::configString('database.redis.client'),
                'host' => self::configString('database.redis.default.host'),
                'port' => self::configString('database.redis.default.port'),
            ],
        ];
    }

    /**
     * Параметры, с которыми подключится сам Laravel: значения из url перекрывают
     * отдельные ключи, а при разделении read/write хост берётся из write.
     *
     * @param  array<array-key, mixed>  $connection
     * @return array<array-key, mixed>
     */
    private static function resolveConnection(array $connection): array
    {
        try {
            $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);
        } catch (\Throwable) {
            // Нечитаемый url: остаются отдельные ключи.
        }

        foreach (['write', 'read'] as $role) {
            if (! isset($connection['host']) && is_array($connection[$role] ?? null)) {
                $connection['host'] = $connection[$role]['host'] ?? null;
            }
        }

        return $connection;
    }

    /** Пароль в портал не уходит ни из user:password@, ни из параметров запроса. */
    private static function maskUrlPassword(string $url): string
    {
        // До последней @: в незакодированном пароле могут быть и @, и /.
        $masked = preg_replace('~^([^:/?#]+://[^:/@]*):.*@~s', '$1:***@', $url);
        $masked = preg_replace('~([?&;](?:password|passwd|pwd|pass)=)[^&;]*~i', '$1***', $masked ?? '');

        return $masked ?? '';
    }

    /** Хост может быть списком: Laravel выбирает из него случайный. */
    private static function toText(mixed $value): string
    {
        if (is_array($value)) {
            return implode(',', array_map(self::toText(...), $value));
        }

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    /** @return array{driver: string, horizon: array<string, mixed>} */
    protected function getQueueInfo(): array
    {
        $horizon = [];

        try {
            $horizon['prefix'] = self::configString('horizon.prefix');
            $supervisors = self::configArray('horizon.defaults');
            $environments = self::configArray('horizon.environments');
            $environment = $environments[self::configString('app.env')] ?? [];
            $horizon['config'] = array_replace_recursive($supervisors, is_array($environment) ? $environment : []);
        } catch (\Throwable $th) {
            $horizon['th'] = $th->getMessage();
        }

        return [
            'driver' => self::configString('queue.default'),
            'horizon' => $horizon,
        ];
    }

    /** @return array{mailer: string, host: string, port: string} */
    protected function getMailInfo(): array
    {
        return [
            'mailer' => self::configString('mail.default'),
            'host' => self::configString('mail.mailers.smtp.host'),
            'port' => self::configString('mail.mailers.smtp.port'),
        ];
    }

    /** @return array{projectId: string, folder: string, webserverExtPort: string} */
    protected function getHealthcheckInfo(): array
    {
        $folder = self::configString('space-healthcheck.folder');
        if (empty($folder) && function_exists('base_path')) {
            $folder = base_path();
        }

        return [
            'projectId' => self::configString('space-healthcheck.projectId'),
            'folder' => $folder,
            'webserverExtPort' => self::configString('space-healthcheck.webserverExtPort'),
        ];
    }

    /** @return array{GOCPA_PROJECT: string, PROJECT_NAME: string} */
    protected function getCloudInfo(): array
    {
        return [
            'GOCPA_PROJECT' => self::configString('app.gocpa_project'),
            'PROJECT_NAME' => self::configString('app.project_name'),
        ];
    }

    /**
     * Get the specified array configuration value.
     *
     * @param  (\Closure():(array<array-key, mixed>|null))|array<array-key, mixed>|null  $default
     * @return array<array-key, mixed>
     */
    public static function configArray(string $key, $default = null): array
    {
        $value = config($key, $default);

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be an array, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Get the specified string configuration value.
     *
     * Числа приводятся к строке: во фреймворке хватает конфигов с числовым
     * дефолтом (например, mail.mailers.smtp.port => env('MAIL_PORT', 2525)),
     * и падать из-за них всей командой нельзя.
     *
     * @param  (\Closure():(string|null))|string|null  $default
     */
    public static function configString(string $key, $default = ''): string
    {
        $value = config($key, $default);
        if (is_null($value)) {
            return '';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException(
                sprintf('Configuration value for key [%s] must be a string, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }
}
