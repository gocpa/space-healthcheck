<?php

declare(strict_types=1);

use GoCPA\SpaceHealthcheck\Health\BaseChecks;
use GoCPA\SpaceHealthcheck\Health\TelegramChannel;
use GoCPA\SpaceHealthcheck\Health\TelegramNotification;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\EnvironmentCheck;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Result;
use Spatie\Health\Facades\Health;
use Spatie\Health\HealthServiceProvider;
use Spatie\Health\ResultStores\InMemoryHealthResultStore;
use Spatie\Health\ResultStores\ResultStore;

beforeEach(function () {
    app()->register(HealthServiceProvider::class);
    Config::set('cache.default', 'array');
    Config::set('health.result_stores', [InMemoryHealthResultStore::class]);
    Config::set('health.notifications.enabled', true);
    Config::set('health.notifications.notifications', [TelegramNotification::class => [TelegramChannel::class]]);
    Config::set('space-healthcheck.telegram', [
        'token' => '123:TOKEN', 'chatId' => '-100500', 'baseUri' => 'https://telegram.test/',
    ]);
});

/** @return list<string> */
function baseCheckNames(): array
{
    return array_map(fn (Check $check): string => class_basename($check), BaseChecks::make());
}

function failingCheck(string $message): Check
{
    return new class($message) extends Check
    {
        public function __construct(private string $message)
        {
            parent::__construct();
            $this->label('Оплата <b>');
            $this->everyMinute();
        }

        public function run(): Result
        {
            return Result::make()->failed($this->message);
        }
    };
}

it('подбирает проверки под конфигурацию проекта', function () {
    Config::set('database.default', 'sqlite');
    Config::set('queue.default', 'sync');
    Config::set('session.driver', 'file');

    expect(baseCheckNames())->toBe(['CacheCheck', 'DatabaseCheck', 'ScheduleCheck', 'DebugModeCheck']);

    Config::set('database.default', 'mysql');
    Config::set('queue.default', 'redis');

    expect(baseCheckNames())->toBe([
        'CacheCheck', 'DatabaseCheck', 'ScheduleCheck', 'DatabaseConnectionCountCheck', 'DatabaseSizeCheck',
        'RedisCheck', 'RedisMemoryUsageCheck', 'QueueCheck', 'DebugModeCheck',
    ]);
});

it('берёт очередь подключения по умолчанию', function () {
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database.queue', 'mail');

    $check = collect(BaseChecks::make())->first(fn (Check $check) => $check instanceof QueueCheck);

    expect($check->getQueues())->toBe(['mail']);
});

it('сверяет окружение с ожидаемым, а debug проверяет только на проде и стейдже', function () {
    Config::set('app.env', 'development');
    Config::set('space-healthcheck.expectedEnvironment', 'testing');
    $checks = collect(BaseChecks::make());

    $environment = $checks->first(fn (Check $check) => $check instanceof EnvironmentCheck);
    expect($environment->run()->status->value)->toBe('ok')
        ->and($checks->first(fn (Check $check) => $check instanceof DebugModeCheck)->shouldRun())->toBeFalse();
});

it('экранирует текст ошибки в сообщении Telegram', function () {
    Http::fake(['telegram.test/*' => Http::response(['ok' => true])]);
    Config::set('app.url', 'https://stand.example');
    Health::checks([failingCheck('SQLSTATE <connection> & "refused"')]);

    $this->artisan('health:check')->assertSuccessful();

    Http::assertSent(function (Request $request) {
        expect($request->url())->toBe('https://telegram.test/bot123:TOKEN/sendMessage')
            ->and($request['chat_id'])->toBe('-100500')
            ->and($request['parse_mode'])->toBe('HTML')
            ->and($request['text'])->toContain('stand.example')
            ->and($request['text'])->toContain('<strong>Оплата &lt;b&gt;</strong>: SQLSTATE &lt;connection&gt; &amp; &quot;refused&quot;');

        return true;
    });
});

it('не превышает предел длины сообщения', function () {
    $results = array_map(function (int $i) {
        $check = failingCheck('x');

        return $check->run()->check($check)->notificationMessage(str_repeat('<', 2000));
    }, range(1, 20));

    $text = (new TelegramNotification($results))->toTelegramHtml();

    expect(mb_strlen($text))->toBeLessThan(4096)->and($text)->toContain('…и ещё');
});

it('сохраняет результаты, когда Telegram недоступен, и не раскрывает токен', function () {
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (RuntimeException $e) use (&$reported) {
        $reported[] = $e->getMessage();

        return false;
    });
    Http::fake(fn () => throw new RuntimeException('cURL error 28 for https://telegram.test/bot123:TOKEN/sendMessage'));
    Health::checks([failingCheck('сбой')]);

    $this->artisan('health:check')->assertSuccessful();

    expect(app(ResultStore::class)->latestResults()->storedCheckResults)->toHaveCount(1)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('bot***')->not->toContain('123:TOKEN')
        // Следующая попытка — через минуту, а не через час.
        ->and(Cache::get('health:latestNotificationSentAt:'.TelegramChannel::class))->toBeNull();
});
