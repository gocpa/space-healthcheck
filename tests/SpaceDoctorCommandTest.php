<?php

declare(strict_types=1);

use GoCPA\SpaceHealthcheck\Git;
use GoCPA\SpaceHealthcheck\Portal;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Facades\Health;
use Spatie\Health\HealthServiceProvider;
use Spatie\Health\ResultStores\CacheHealthResultStore;

beforeEach(function () {
    app()->register(HealthServiceProvider::class);
    Config::set('cache.default', 'array');
    Config::set('health.result_stores', [CacheHealthResultStore::class => ['store' => 'array']]);
    Config::set('health.notifications.enabled', false);
    Config::set('space-healthcheck.secretKey', 'mitrofan');
    Config::set('space-healthcheck.projectId', 12);
    $this->mock(Git::class)->shouldReceive('run')->andReturn([
        'branchName' => 'main', 'tag' => null, 'hash' => str_repeat('a', 40), 'date' => null,
    ]);
});

it('подтверждает полностью подключённый проект и не создаёт деплой', function () {
    Http::fake([Portal::DEFAULT_WEBHOOK_URL => Http::response(['message' => 'invalid'], 422)]);
    Health::checks([CacheCheck::new(), ScheduleCheck::new()]);
    app(Schedule::class)->command('health:check');
    app(Schedule::class)->command('health:schedule-check-heartbeat');
    $this->artisan('health:check');

    $this->artisan('gocpaspace:doctor')
        ->expectsOutputToContain('секрет принят')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->data() === ['app' => ['url' => config('app.url')], 'deploy' => ['event' => 'doctor']]
        && $request->header('x-space-secret-key') === ['mitrofan']);
});

it('находит неполадки', function () {
    Http::fake([Portal::DEFAULT_WEBHOOK_URL => Http::response('', 404)]);

    $this->artisan('gocpaspace:doctor')
        ->expectsOutputToContain('ни одна не зарегистрирована')
        ->expectsOutputToContain('нет команды health:check')
        ->expectsOutputToContain('ещё не сохранялись')
        ->expectsOutputToContain('секрет не принят')
        ->assertFailed();
});

it('не обращается к порталу с --offline и без секрета', function (array $options, ?string $secret) {
    Http::fake();
    Config::set('space-healthcheck.secretKey', $secret);

    $this->artisan('gocpaspace:doctor', $options)->assertFailed();

    Http::assertNothingSent();
})->with([[['--offline' => true], 'mitrofan'], [[], null]]);
