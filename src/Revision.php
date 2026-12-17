<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

/**
 * Какой коммит развёрнут. Основной источник — .git/, но в docker-образе его
 * обычно нет, поэтому дальше по порядку: переменные окружения
 * GOCPASPACE_HEALTHCHECK_GIT_* и файл REVISION в корне проекта.
 */
final class Revision
{
    /**
     * @return array{"branchName": ?string, "tag": ?string, "hash": ?string, "date": ?int}
     *
     * @throws \Throwable если коммит не нашёлся нигде, а .git/ не читается
     */
    public function run(): array
    {
        $git = null;

        try {
            $git = app(Git::class)->run();
            if ($git['hash'] !== null) {
                return $git;
            }
        } catch (\Throwable $exception) {
            // Бросим, если запасных источников тоже нет.
        }

        $fallback = $this->fromConfig() ?? $this->fromFile();
        if ($fallback !== null) {
            return $fallback;
        }

        return $git ?? throw $exception;
    }

    /** @return array{"branchName": ?string, "tag": ?string, "hash": string, "date": null}|null */
    private function fromConfig(): ?array
    {
        $hash = $this->normalizeHash(config('space-healthcheck.git.commit'));
        if ($hash === null) {
            return null;
        }

        $branch = config('space-healthcheck.git.branch');
        $tag = config('space-healthcheck.git.tag');

        return [
            'branchName' => is_string($branch) && $branch !== '' ? $branch : null,
            'tag' => is_string($tag) && $tag !== '' ? $tag : null,
            'hash' => $hash,
            'date' => null,
        ];
    }

    /** @return array{"branchName": null, "tag": null, "hash": string, "date": null}|null */
    private function fromFile(): ?array
    {
        $path = base_path('REVISION');
        $hash = is_file($path) ? $this->normalizeHash(@file_get_contents($path)) : null;

        return $hash === null ? null : ['branchName' => null, 'tag' => null, 'hash' => $hash, 'date' => null];
    }

    /** Портал сопоставляет коммиты по полному хешу, сокращённый ему бесполезен. */
    private function normalizeHash(mixed $value): ?string
    {
        $hash = is_string($value) ? strtolower(trim($value)) : '';

        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $hash) === 1 ? $hash : null;
    }
}
