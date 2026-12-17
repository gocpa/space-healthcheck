<?php

declare(strict_types=1);

namespace GoCPA\SpaceHealthcheck;

/**
 * Чтение ссылок из репозитория в формате reftable (git init --ref-format=reftable).
 *
 * В таком репозитории нет ни refs/, ни packed-refs, а в файле HEAD стоит заглушка
 * "ref: refs/heads/.invalid". Настоящие ссылки, включая HEAD, лежат в бинарных
 * таблицах .git/reftable/*.ref; их порядок задаёт tables.list, поздние перекрывают ранние.
 *
 * Формат: https://git-scm.com/docs/reftable
 *
 * @phpstan-type RefRecord array{hash: ?string, peeled: ?string, target: ?string}
 */
final class Reftable
{
    private const VALUE_DELETION = 0;

    private const VALUE_HASH = 1;

    private const VALUE_HASH_AND_PEELED = 2;

    private const VALUE_SYMREF = 3;

    /** git может сжать таблицы между чтением tables.list и самих файлов. */
    private const READ_ATTEMPTS = 3;

    public static function exists(string $gitDirectory): bool
    {
        return is_file("{$gitDirectory}/reftable/tables.list");
    }

    /**
     * @return array<string, RefRecord>
     */
    public static function read(string $gitDirectory): array
    {
        for ($attempt = 0; $attempt < self::READ_ATTEMPTS; $attempt++) {
            $refs = self::readStack("{$gitDirectory}/reftable");
            if ($refs !== null) {
                return $refs;
            }
        }

        return [];
    }

    /** @return array<string, RefRecord>|null null — таблица исчезла, список нужно перечитать */
    private static function readStack(string $directory): ?array
    {
        $list = @file_get_contents("{$directory}/tables.list");
        if ($list === false) {
            return null;
        }

        $refs = [];
        foreach (preg_split('/\R/', trim($list)) ?: [] as $name) {
            if ($name === '') {
                continue;
            }

            $data = @file_get_contents("{$directory}/{$name}");
            if ($data === false) {
                return null;
            }

            foreach (self::parseTable($data) as $ref => $record) {
                if ($record === null) {
                    unset($refs[$ref]);
                } else {
                    $refs[$ref] = $record;
                }
            }
        }

        return $refs;
    }

    /** @return array<string, RefRecord|null> null — ссылка удалена */
    private static function parseTable(string $data): array
    {
        if (! str_starts_with($data, 'REFT')) {
            return [];
        }

        // Заголовок: магия, версия (1 байт), размер блока (3), два update_index (по 8),
        // в версии 2 — ещё идентификатор хеша (4).
        $version = self::uint($data, 4, 1);
        $headerSize = $version === 2 ? 28 : 24;
        $hashLength = $version === 2 && substr($data, 24, 4) === 's256' ? 32 : 20;
        $blockSize = self::uint($data, 5, 3);

        $records = [];
        $blockStart = 0;
        $position = $headerSize;

        // Блоки ссылок идут подряд с начала файла; за ними индексы и журнал.
        while (($data[$position] ?? '') === 'r') {
            // Длина первого блока считается вместе с заголовком файла.
            $blockLength = self::uint($data, $position + 1, 3);
            $blockEnd = $blockStart + $blockLength;
            if ($blockEnd <= $position || $blockEnd > strlen($data)) {
                break;
            }

            $restarts = self::uint($data, $blockEnd - 2, 2);
            $records = array_merge(
                $records,
                self::parseRecords($data, $position + 4, $blockEnd - 2 - $restarts * 3, $hashLength)
            );

            // Блоки выровнены по размеру; нулевой размер — блоки без выравнивания.
            $blockStart = $blockSize > 0 ? $blockStart + $blockSize : $blockEnd;
            $position = $blockStart;
        }

        return $records;
    }

    /** @return array<string, RefRecord|null> */
    private static function parseRecords(string $data, int $position, int $end, int $hashLength): array
    {
        $records = [];
        $name = '';

        while ($position < $end) {
            // Имя хранится как общий с предыдущей записью префикс плюс окончание.
            $prefixLength = self::varint($data, $position);
            $suffix = self::varint($data, $position);
            $suffixLength = $suffix >> 3;
            $name = substr($name, 0, $prefixLength).substr($data, $position, $suffixLength);
            $position += $suffixLength;

            self::varint($data, $position); // update_index не нужен

            $record = ['hash' => null, 'peeled' => null, 'target' => null];
            switch ($suffix & 0x07) {
                case self::VALUE_DELETION:
                    $record = null;
                    break;
                case self::VALUE_HASH:
                    $record['hash'] = bin2hex(substr($data, $position, $hashLength));
                    $position += $hashLength;
                    break;
                case self::VALUE_HASH_AND_PEELED:
                    $record['hash'] = bin2hex(substr($data, $position, $hashLength));
                    $record['peeled'] = bin2hex(substr($data, $position + $hashLength, $hashLength));
                    $position += 2 * $hashLength;
                    break;
                case self::VALUE_SYMREF:
                    $targetLength = self::varint($data, $position);
                    $record['target'] = substr($data, $position, $targetLength);
                    $position += $targetLength;
                    break;
                default:
                    // Неизвестный тип: длина значения неизвестна, дальше читать нельзя.
                    return $records;
            }

            $records[$name] = $record;
        }

        return $records;
    }

    private static function uint(string $data, int $position, int $length): int
    {
        $value = 0;
        for ($i = 0; $i < $length; $i++) {
            $value = ($value << 8) | ord($data[$position + $i] ?? "\0");
        }

        return $value;
    }

    /** Кодировка та же, что у смещения OFS_DELTA в packfile. */
    private static function varint(string $data, int &$position): int
    {
        $byte = ord($data[$position] ?? "\0");
        $position++;
        $value = $byte & 0x7F;

        while (($byte & 0x80) !== 0) {
            $byte = ord($data[$position] ?? "\0");
            $position++;
            $value = (($value + 1) << 7) | ($byte & 0x7F);
        }

        return $value;
    }
}
