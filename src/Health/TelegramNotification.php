<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Health;

use Spatie\Health\Checks\Result;
use Spatie\Health\Notifications\CheckFailedNotification;

/**
 * Сообщение о непройденных проверках. Подключается в config/health.php:
 *
 *     'notifications' => [TelegramNotification::class => [TelegramChannel::class]],
 */
class TelegramNotification extends CheckFailedNotification
{
    /** Предел Telegram — 4096 символов на сообщение, запас оставлен под заголовок. */
    private const TEXT_LIMIT = 3500;

    private const RESULT_LIMIT = 500;

    /** Текст в разметке HTML: всё, что пришло извне, экранируется. */
    public function toTelegramHtml(): string
    {
        $lines = [];
        $length = 0;

        foreach ($this->results as $result) {
            $line = $this->formatResult($result);
            $length += mb_strlen($line);
            if ($lines !== [] && $length > self::TEXT_LIMIT) {
                $lines[] = sprintf('…и ещё %d', count($this->results) - count($lines));
                break;
            }
            $lines[] = $line;
        }

        return sprintf(
            "<strong>Здоровье проекта %s <u>(%s)</u> под угрозой:</strong>\n%s",
            e($this->domain()),
            e((string) app()->environment()),
            implode("\n", $lines),
        );
    }

    private function formatResult(Result $result): string
    {
        // Обрезаем до экранирования, чтобы не разрезать &lt; пополам.
        return sprintf(
            '%s <strong>%s</strong>: %s',
            self::emoji((string) $result->status->value),
            e($result->check->getLabel()),
            e(mb_strimwidth($result->getNotificationMessage(), 0, self::RESULT_LIMIT, '…')),
        );
    }

    private function domain(): string
    {
        $url = config('app.url');
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) ? $host : (is_string($url) ? $url : '');
    }

    private static function emoji(string $status): string
    {
        return match ($status) {
            'ok' => '💚',
            'warning' => '🟡',
            'failed' => '🔴',
            'crashed' => '💔',
            'skipped' => '⚪',
            default => '🔵',
        };
    }
}
