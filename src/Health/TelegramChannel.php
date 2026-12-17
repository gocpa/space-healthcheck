<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck\Health;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Отправка в Telegram без сторонних пакетов.
 *
 * Исключений наружу не бросает: health:check сначала шлёт уведомление и только потом
 * сохраняет результаты, поэтому недоступный Telegram оставил бы портал без данных.
 */
class TelegramChannel
{
    public function send(object $notifiable, TelegramNotification $notification): void
    {
        $token = self::setting('token');

        try {
            $chatId = self::setting('chatId');
            if ($token === '' || $chatId === '') {
                throw new RuntimeException('не заданы TELEGRAM_BOT_TOKEN и TELEGRAM_HEALTH_CHAT_ID');
            }

            $response = Http::acceptJson()
                ->timeout(10)
                ->withoutRedirecting()
                ->post(rtrim(self::setting('baseUri') ?: 'https://api.telegram.org', '/')."/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $notification->toTelegramHtml(),
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);

            if (! $response->successful()) {
                throw new RuntimeException(sprintf('HTTP %d %s', $response->status(), mb_substr($response->body(), 0, 300)));
            }
        } catch (\Throwable $th) {
            $this->resetThrottle();

            // Адрес с токеном попадает в текст ошибок cURL, поэтому исходное исключение не передаём.
            $message = $token === '' ? $th->getMessage() : str_replace($token, '***', $th->getMessage());
            report(new RuntimeException('Уведомление о здоровье не ушло в Telegram: '.$message));
        }
    }

    /** Отметка об отправке ставится заранее; без сброса следующая попытка была бы через час. */
    private function resetThrottle(): void
    {
        try {
            $key = config('health.notifications.throttle_notifications_key', 'health:latestNotificationSentAt:');
            Cache::forget((is_string($key) ? $key : '').static::class);
        } catch (\Throwable) {
            // Кэш недоступен — сбрасывать нечего.
        }
    }

    private static function setting(string $key): string
    {
        $value = config("space-healthcheck.telegram.{$key}");

        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
