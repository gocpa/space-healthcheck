<?php

use GoCPA\SpaceHealthcheck\Git;
use Illuminate\Support\Facades\Config;
use Mockery\MockInterface;
use Spatie\Health\ResultStores\ResultStore;
use Spatie\Health\ResultStores\StoredCheckResults\StoredCheckResults;

use function Pest\Laravel\getJson;

beforeEach(function () {
    Config::set('space-healthcheck.secretKey', 'mitrofan');

    // Мокаем класс гита
    $this->mock(Git::class, function (MockInterface $mock) {
        $mock->shouldReceive('run')->andReturn([
            'branchName' => 'main',
            'tag' => 'v2.1.3',
            'hash' => '9869cc2',
            'date' => time(),
        ]);
    });
});

it('has result with correct secretKey', function () {
    expect(getJson('/space/check', ['x-space-secret-key' => 'mitrofan']))->assertOk();
});

it('отдаёт все секции ответа', function () {
    $this->mock(ResultStore::class, function (MockInterface $mock) {
        $mock->shouldReceive('latestResults')->andReturnNull();
    });

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertOk()
        ->assertJsonStructure(['generatedAt', 'environment', 'name', 'env', 'debug', 'git', 'composer'])
        ->assertJsonMissingPath('exception')
        ->assertJsonPath('git.branchName', 'main')
        ->assertJsonPath('health', null);
});

it('не теряет остальные секции, когда health недоступен', function () {
    // spatie/laravel-health — опциональная зависимость, ResultStore может не резолвиться.
    app()->bind(ResultStore::class, fn () => throw new RuntimeException('health недоступен'));

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertOk()
        ->assertJsonStructure(['generatedAt', 'environment', 'name', 'env', 'debug', 'git', 'composer', 'exception'])
        ->assertJsonPath('exception', 'health недоступен')
        ->assertJsonPath('env', config('app.env'));
});

it('кладёт текст ошибки в git.exception, если репозитория нет', function () {
    // Настоящий Git вместо мока: в каталоге testbench нет .git/.
    app()->bind(Git::class, fn () => new Git);

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertOk()
        ->assertJsonPath('git.exception', 'git not found')
        // остальные секции при этом на месте
        ->assertJsonStructure(['generatedAt', 'name', 'env', 'debug', 'composer']);
});

it('отдаёт данные health, когда они есть', function () {
    $this->mock(ResultStore::class, function (MockInterface $mock) {
        $results = Mockery::mock(StoredCheckResults::class);
        $results->shouldReceive('toJson')->andReturn('{"finishedAt":1700000000,"checkResults":[]}');
        $mock->shouldReceive('latestResults')->andReturn($results);
    });

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertOk()
        ->assertJsonPath('health.finishedAt', 1700000000)
        ->assertJsonPath('health.checkResults', []);
});

it('has result with incorrect secretKey', function () {
    expect(getJson('/space/check', ['x-space-secret-key' => 'invalid-secret-key']))->assertNotFound();
});

it('has result with empty secretKey', function () {
    expect(getJson('/space/check'))->assertNotFound();
});

it('has no result without secretKey', function () {
    Config::set('space-healthcheck.secretKey', null);

    expect(getJson('/space/check')->assertForbidden());
});

it('не падает на тексте не в UTF-8', function () {
    $this->mock(Git::class, function (MockInterface $mock) {
        $mock->shouldReceive('run')->andReturn([
            'branchName' => "ветка-\xCF\xF0", 'tag' => null, 'hash' => null, 'date' => null,
        ]);
    });

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertOk()
        ->assertJsonPath('git.branchName', "ветка-\u{FFFD}\u{FFFD}");
});

it('сообщает о свежести результатов health', function (int $age, string $status) {
    $this->freezeSecond();
    $finishedAt = now()->getTimestamp() - $age;
    $this->mock(ResultStore::class, function (MockInterface $mock) use ($finishedAt) {
        $results = Mockery::mock(StoredCheckResults::class);
        $results->shouldReceive('toJson')->andReturn(json_encode(['finishedAt' => $finishedAt, 'checkResults' => []]));
        $mock->shouldReceive('latestResults')->andReturn($results);
    });

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertJsonPath('healthStatus', ['status' => $status, 'finishedAt' => $finishedAt, 'ageSeconds' => $age]);
})->with([[60, 'ok'], [301, 'stale']]);

it('помечает результаты health недоступными при сбое базы', function () {
    app()->bind(ResultStore::class, fn () => throw new PDOException('нет базы'));

    getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
        ->assertOk()
        ->assertJsonPath('exception', 'нет базы')
        ->assertJsonPath('healthStatus.status', 'unavailable')
        ->assertJsonPath('runtime.pendingMigrations', null)
        ->assertJsonPath('runtime.php', PHP_VERSION);
});

it('считает невыполненные миграции', function () {
    config()->set('database.default', 'testing');
    config()->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $directory = sys_get_temp_dir().'/space-healthcheck-migrations-'.bin2hex(random_bytes(6));
    mkdir($directory);
    touch($directory.'/2026_01_01_000000_first.php');
    touch($directory.'/2026_01_02_000000_second.php');
    app()->useDatabasePath($directory.'/none');
    app('migrator')->path($directory);
    app('migrator')->getRepository()->createRepository();
    app('migrator')->getRepository()->log('2026_01_01_000000_first', 1);

    try {
        getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])->assertJsonPath('runtime.pendingMigrations', 1);
    } finally {
        array_map('unlink', glob($directory.'/*'));
        rmdir($directory);
    }
});

it('отвечает в режиме обслуживания', function () {
    $this->artisan('down');

    try {
        getJson('/space/check', ['x-space-secret-key' => 'mitrofan'])
            ->assertOk()
            ->assertJsonPath('runtime.maintenance', true);
        getJson('/space/check')->assertNotFound();
        getJson('/other')->assertStatus(503);
    } finally {
        $this->artisan('up');
    }
});
