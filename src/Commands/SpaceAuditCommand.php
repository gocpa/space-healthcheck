<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Commands;

use GoCPA\SpaceHealthcheck\Audit;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(
    name: 'gocpaspace:audit',
    description: 'Поиск известных уязвимостей в установленных пакетах',
)]
final class SpaceAuditCommand extends Command
{
    /** @var string */
    protected $signature = 'gocpaspace:audit
        {--if-needed : Пропустить, если за последние сутки уже проверяли и версии пакетов не менялись}';

    public function handle(Audit $audit): int
    {
        if ($this->option('if-needed') && $audit->isFresh()) {
            $this->info('Проверка не нужна: итог свежий');

            return self::SUCCESS;
        }

        try {
            $report = $audit->run();
        } catch (\Throwable $th) {
            $this->error('Не удалось проверить пакеты: '.$th->getMessage());

            return self::FAILURE;
        }

        if ($report['total'] === 0) {
            $this->info('Известных уязвимостей нет');

            return self::SUCCESS;
        }

        $this->table(
            ['Пакет', 'Версия', 'Уровень', 'Уязвимостей'],
            array_map(fn (array $package): array => array_values($package), $report['packages']),
        );
        $this->warn(sprintf(
            'Уязвимостей: %d (critical: %d, high: %d). Подробности — composer audit',
            $report['total'],
            $report['severities']['critical'],
            $report['severities']['high'],
        ));

        // Найденные уязвимости — не сбой команды: она работает в планировщике.
        return self::SUCCESS;
    }
}
