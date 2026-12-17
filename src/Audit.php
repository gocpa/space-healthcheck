<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Известные уязвимости установленных пакетов — то же, что composer audit --no-dev,
 * но без запуска composer: на стенде его может не быть.
 *
 * Итог лежит в кэше: /space/check только читает его и наружу не ходит.
 *
 * @phpstan-type AuditReport array{
 *     checkedAt: int,
 *     total: int,
 *     severities: array<string, int>,
 *     packages: list<array{name: string, version: string, severity: string, advisories: int}>
 * }
 */
final class Audit
{
    public const API_URL = 'https://packagist.org/api/security-advisories/';

    private const CACHE_KEY = 'space-healthcheck:audit';

    private const CACHE_DAYS = 30;

    private const FRESH_SECONDS = 86400;

    private const TIMEOUT_SECONDS = 15;

    /** От самой опасной. */
    private const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    /** @var array<string, string> имя пакета => нормализованная версия */
    private array $packages;

    /** @param  array<string, string>|null  $packages  null — всё, что установлено, кроме dev */
    public function __construct(?array $packages = null)
    {
        $this->packages = $packages ?? self::installedPackages();
    }

    /**
     * Сверяется с базой Packagist и запоминает итог.
     *
     * @param  int  $timeout  сколько секунд ждать ответа Packagist
     * @return AuditReport
     *
     * @throws \Throwable если база недоступна: прежний итог тогда остаётся
     */
    public function run(int $timeout = self::TIMEOUT_SECONDS): array
    {
        $packages = [];
        $severities = array_fill_keys(self::SEVERITIES, 0);

        foreach ($this->fetchAdvisories($timeout) as $name => $advisories) {
            $version = $this->packages[$name] ?? null;
            if ($version === null || ! is_array($advisories)) {
                continue;
            }

            $found = [];
            foreach ($advisories as $advisory) {
                if (is_array($advisory) && self::affects($advisory['affectedVersions'] ?? null, $version)) {
                    $severity = $advisory['severity'] ?? null;
                    $severity = is_string($severity) && isset($severities[$severity]) ? $severity : 'unknown';
                    $severities[$severity]++;
                    $found[] = array_search($severity, self::SEVERITIES, true);
                }
            }

            if ($found !== []) {
                $packages[] = [
                    'name' => $name,
                    'version' => $version,
                    'severity' => self::SEVERITIES[min($found)],
                    'advisories' => count($found),
                ];
            }
        }

        usort($packages, fn (array $a, array $b): int => [array_search($a['severity'], self::SEVERITIES, true), $a['name']]
            <=> [array_search($b['severity'], self::SEVERITIES, true), $b['name']]);

        $report = [
            'checkedAt' => now()->getTimestamp(),
            'total' => array_sum($severities),
            'severities' => $severities,
            'packages' => $packages,
        ];

        Cache::put(self::CACHE_KEY, ['fingerprint' => $this->fingerprint(), 'report' => $report], now()->addDays(self::CACHE_DAYS));

        return $report;
    }

    /** @return AuditReport|null null — аудит ещё не выполнялся или кэш недоступен */
    public function latest(): ?array
    {
        return $this->cached()['report'] ?? null;
    }

    /** Повторять рано: с прошлого аудита не прошли сутки и версии пакетов не менялись. */
    public function isFresh(): bool
    {
        $cached = $this->cached();

        return $cached !== null
            && $cached['fingerprint'] === $this->fingerprint()
            && now()->getTimestamp() - $cached['report']['checkedAt'] < self::FRESH_SECONDS;
    }

    /** @return array{fingerprint: string, report: AuditReport}|null */
    private function cached(): ?array
    {
        try {
            $cached = Cache::get(self::CACHE_KEY);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($cached) || ! isset($cached['fingerprint'], $cached['report'])) {
            return null;
        }

        /** @var array{fingerprint: string, report: AuditReport} $cached */
        return $cached;
    }

    private function fingerprint(): string
    {
        return hash('sha256', serialize($this->packages));
    }

    /** @return array<string, mixed> */
    private function fetchAdvisories(int $timeout): array
    {
        if ($this->packages === []) {
            return [];
        }

        $advisories = Http::acceptJson()
            ->asForm()
            ->timeout($timeout)
            ->post(self::API_URL, ['packages' => array_keys($this->packages)])
            ->throw()
            ->json('advisories');

        // Без этой проверки чужой ответ (например, страница прокси) сошёл бы за «уязвимостей нет».
        if (! is_array($advisories)) {
            throw new \RuntimeException('неожиданный ответ Packagist');
        }

        /** @var array<string, mixed> $advisories */
        return $advisories;
    }

    private static function affects(mixed $constraint, string $version): bool
    {
        try {
            return is_string($constraint) && Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            // Версия или диапазон не разбираются: у dev-веток номера версии нет.
            return false;
        }
    }

    /** @return array<string, string> */
    private static function installedPackages(): array
    {
        $packages = [];

        foreach (InstalledVersions::getAllRawData() as $data) {
            foreach ($data['versions'] as $name => $package) {
                // Без версии — замещённые пакеты (replace, provide).
                if (! isset($package['version'])
                    || $package['dev_requirement']
                    || $name === $data['root']['name']
                    // Свои пакеты в базе не числятся, их имена наружу не передаём.
                    || str_starts_with($name, 'gocpa/')) {
                    continue;
                }
                $packages[$name] ??= $package['version'];
            }
        }

        ksort($packages);

        return $packages;
    }
}
