<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

use Spatie\Health\ResultStores\ResultStore;

/**
 * Последние результаты spatie/laravel-health и их свежесть.
 *
 * Проверки запускает планировщик, поэтому при остановке cron в хранилище остаётся
 * последний зелёный результат. Отличить его от живого можно только по возрасту.
 */
final class HealthResults
{
    /** Данные свежие; сами проверки при этом могут быть красными. */
    public const OK = 'ok';

    public const STALE = 'stale';

    /** Результатов нет: пакет не установлен, проверки не запускались или хранилище недоступно. */
    public const UNAVAILABLE = 'unavailable';

    private const DEFAULT_STALE_AFTER_MINUTES = 5;

    /** @return array<array-key, mixed>|null */
    public function latest(): ?array
    {
        $latestResults = app(ResultStore::class)->latestResults();
        if ($latestResults === null) {
            return null;
        }

        $result = json_decode($latestResults->toJson(), true);

        return is_array($result) ? $result : null;
    }

    /**
     * @param  array<array-key, mixed>|null  $health
     * @return array{status: string, finishedAt: ?int, ageSeconds: ?int}
     */
    public function status(?array $health): array
    {
        $finishedAt = $health['finishedAt'] ?? null;
        if (! is_numeric($finishedAt)) {
            return ['status' => self::UNAVAILABLE, 'finishedAt' => null, 'ageSeconds' => null];
        }

        $age = max(0, now()->getTimestamp() - (int) $finishedAt);

        return [
            'status' => $age > $this->staleAfterMinutes() * 60 ? self::STALE : self::OK,
            'finishedAt' => (int) $finishedAt,
            'ageSeconds' => $age,
        ];
    }

    private function staleAfterMinutes(): int
    {
        $minutes = config('space-healthcheck.staleAfterMinutes');

        return is_numeric($minutes) && (int) $minutes > 0 ? (int) $minutes : self::DEFAULT_STALE_AFTER_MINUTES;
    }
}
