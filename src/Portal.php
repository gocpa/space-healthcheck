<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Запросы к вебхуку gocpa.space. */
final class Portal
{
    public const DEFAULT_WEBHOOK_URL = 'https://gocpa.space/api/webhooks/project/environments/update';

    public static function webhookUrl(): string
    {
        $url = config('space-healthcheck.webhookUrl');

        return is_string($url) && $url !== '' ? $url : self::DEFAULT_WEBHOOK_URL;
    }

    public static function request(string $secretKey): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(15)
            // При редиректе на другой хост Guzzle убирает только Authorization и Cookie,
            // а заголовок с секретом ушёл бы вместе с телом.
            ->withoutRedirecting()
            ->withHeader('x-space-secret-key', $secretKey);
    }
}
