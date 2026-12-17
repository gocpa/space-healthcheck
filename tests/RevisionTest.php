<?php

declare(strict_types=1);

use GoCPA\SpaceHealthcheck\Git;
use GoCPA\SpaceHealthcheck\Revision;
use Illuminate\Support\Facades\Config;

beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/space-healthcheck-revision-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
    app()->setBasePath($this->directory);
});

afterEach(function () {
    @unlink($this->directory.'/REVISION');
    @rmdir($this->directory);
});

it('берёт коммит из окружения, когда нет .git', function () {
    Config::set('space-healthcheck.git', ['commit' => str_repeat('A', 40), 'branch' => 'main', 'tag' => '']);

    expect((new Revision)->run())->toBe([
        'branchName' => 'main', 'tag' => null, 'hash' => str_repeat('a', 40), 'date' => null,
    ]);
});

it('берёт коммит из файла REVISION', function () {
    file_put_contents($this->directory.'/REVISION', str_repeat('b', 40)."\n");

    expect((new Revision)->run()['hash'])->toBe(str_repeat('b', 40));
});

it('не принимает сокращённый хеш', function () {
    Config::set('space-healthcheck.git.commit', 'abc1234');

    expect(fn () => (new Revision)->run())->toThrow(Exception::class, 'git not found');
});

it('предпочитает .git', function () {
    Config::set('space-healthcheck.git.commit', str_repeat('a', 40));
    $git = ['branchName' => 'main', 'tag' => null, 'hash' => str_repeat('c', 40), 'date' => 1];
    $this->mock(Git::class)->shouldReceive('run')->andReturn($git);

    expect((new Revision)->run())->toBe($git);
});
