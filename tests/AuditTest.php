<?php

declare(strict_types=1);

use GoCPA\SpaceHealthcheck\Audit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\getJson;

beforeEach(function () {
    Config::set('cache.default', 'array');
    Config::set('space-healthcheck.secretKey', 'mitrofan');
});

/** @param array<string, string> $packages */
function bindAudit(array $packages): void
{
    app()->bind(Audit::class, fn () => new Audit($packages));
}

function fakeAdvisories(array $advisories): void
{
    Http::fake([Audit::API_URL => Http::response(['advisories' => $advisories])]);
}

it('отбирает уязвимости установленных версий', function () {
    $this->freezeSecond();
    bindAudit(['acme/a' => '1.5.0.0', 'acme/b' => '2.0.0.0', 'acme/c' => '3.0.0.0', 'acme/d' => 'dev-main']);
    fakeAdvisories([
        'acme/a' => [
            ['affectedVersions' => '>=1.0,<1.5.1|>=2.0,<2.1', 'severity' => 'low'],
            ['affectedVersions' => '<1.4', 'severity' => 'critical'],
            ['affectedVersions' => '<2.0', 'severity' => null],
        ],
        'acme/b' => [['affectedVersions' => '<=2.0.0', 'severity' => 'high']],
        'acme/c' => [['affectedVersions' => '<3.0', 'severity' => 'high'], ['affectedVersions' => 'мусор']],
        'acme/d' => [['affectedVersions' => '<3.0', 'severity' => 'high']],
    ]);

    $this->artisan('gocpaspace:audit')->expectsOutputToContain('Уязвимостей: 3')->assertSuccessful();

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])->assertJsonPath('audit', [
        'checkedAt' => now()->getTimestamp(),
        'total' => 3,
        'severities' => ['critical' => 0, 'high' => 1, 'medium' => 0, 'low' => 1, 'unknown' => 1],
        'packages' => [
            ['name' => 'acme/b', 'version' => '2.0.0.0', 'severity' => 'high', 'advisories' => 1],
            ['name' => 'acme/a', 'version' => '1.5.0.0', 'severity' => 'low', 'advisories' => 2],
        ],
    ]);
});

it('передаёт только имена установленных пакетов без gocpa', function () {
    fakeAdvisories([]);

    $this->artisan('gocpaspace:audit')->expectsOutputToContain('уязвимостей нет')->assertSuccessful();

    Http::assertSent(function (Request $request) {
        $names = $request->data()['packages'];
        expect($names)->toContain('composer/semver')
            ->and(array_filter($names, fn (string $name) => str_starts_with($name, 'gocpa/')))->toBe([])
            // dev-зависимость
            ->and($names)->not->toContain('pestphp/pest');

        return $request->isForm();
    });
});

it('сохраняет прежний итог, если база недоступна', function (mixed $body, int $status) {
    bindAudit(['acme/a' => '1.0.0.0']);
    Http::fake([Audit::API_URL => Http::sequence()->push(['advisories' => []])->push($body, $status)]);

    $this->artisan('gocpaspace:audit')->assertSuccessful();
    $report = app(Audit::class)->latest();
    $this->artisan('gocpaspace:audit')->assertFailed();

    expect(app(Audit::class)->latest())->toBe($report)->not->toBeNull();
})->with([['fail', 500], ['<html>прокси</html>', 200]]);

it('с --if-needed повторяет проверку через сутки и после обновления пакетов', function () {
    fakeAdvisories([]);
    $run = fn () => $this->artisan('gocpaspace:audit', ['--if-needed' => true])->run();

    bindAudit(['acme/a' => '1.0.0.0']);
    $run();
    $run();
    Http::assertSentCount(1);

    bindAudit(['acme/a' => '1.0.1.0']);
    $run();
    Http::assertSentCount(2);

    $this->travel(25)->hours();
    $run();
    Http::assertSentCount(3);
});

it('не роняет эндпоинт без итога и при недоступном кэше', function () {
    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])->assertJsonPath('audit', null);

    Cache::shouldReceive('get')->andThrow(new RuntimeException('нет кэша'));
    expect(app(Audit::class)->latest())->toBeNull();
});

it('сам встаёт в планировщик', function () {
    $commands = array_map(fn ($event) => (string) $event->command, app(Schedule::class)->events());

    expect(implode("\n", $commands))->toContain('gocpaspace:audit --if-needed');
});

/** Деплой: кэш очищен, портал принимает отчёт. */
function fakeDeploy(mixed $packagist): void
{
    bindAudit(['acme/a' => '1.0.0.0']);
    Http::fake([
        Audit::API_URL => $packagist,
        'https://gocpa.space/*' => Http::response(['ok' => true]),
    ]);
}

it('обновляет итог перед отчётом о завершённом деплое', function (array $options) {
    fakeDeploy(Http::response(['advisories' => ['acme/a' => [['affectedVersions' => '<2.0', 'severity' => 'high']]]]));

    $this->artisan('gocpaspace:send-environment', $options)->assertSuccessful();

    expect(Http::recorded()->map(fn (array $pair) => parse_url($pair[0]->url(), PHP_URL_HOST))->all())
        ->toBe(['packagist.org', 'gocpa.space'])
        ->and(app(Audit::class)->latest()['total'] ?? null)->toBe(1);

    // Итог свежий — второй отчёт в Packagist не ходит.
    $this->artisan('gocpaspace:send-environment', $options)->assertSuccessful();
    Http::assertSentCount(3);
})->with([[[]], [['--event' => 'finished']]]);

it('не запускает аудит на других этапах и когда он отключён', function (string $event, bool $enabled) {
    fakeDeploy(Http::response(['advisories' => []]));
    Config::set('space-healthcheck.audit', $enabled);

    $this->artisan('gocpaspace:send-environment', ['--event' => $event])->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => $request->url() === Audit::API_URL);
    Http::assertSentCount(1);
})->with([['started', true], ['failed', true], ['finished', false]]);

it('отправляет отчёт, даже если аудит не удался', function (Closure $packagist) {
    fakeDeploy($packagist);

    $this->artisan('gocpaspace:send-environment')
        ->expectsOutputToContain('Не удалось проверить пакеты')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://gocpa.space/'));
})->with([
    'ошибка 500' => [fn () => fn () => Http::response('fail', 500)],
    'таймаут' => [fn () => fn () => throw new ConnectionException('timed out')],
]);
