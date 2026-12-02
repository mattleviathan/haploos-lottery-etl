<?php

namespace App\Etl;

use DateTimeImmutable;

/**
 * Converts raw CSV values for storage. Failures name the row and column but
 * never include the value.
 */
final class Field
{
    public const REPORT_DATETIME = 'Ymd_His';

    public static function text(?string $value, int $max, int $row, string $column): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $max) {
            throw new InvalidFileException("Row {$row}: {$column} is longer than {$max} characters.");
        }

        return $value;
    }

    public static function required(?string $value, int $max, int $row, string $column): string
    {
        return self::text($value, $max, $row, $column)
            ?? throw new InvalidFileException("Row {$row}: {$column} is empty.");
    }

    public static function decimal(?string $value, int $row, string $column): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! preg_match('/^-?\d{1,14}(\.\d{1,4})?$/', $value)) {
            throw new InvalidFileException("Row {$row}: {$column} is not a decimal amount.");
        }

        return $value;
    }

    /** @return string|null The value as Y-m-d H:i:s (or Y-m-d for date-only formats), timezone untouched. */
    public static function dateTime(?string $value, string $format, int $row, string $column): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);

        if (! $parsed || $parsed->format($format) !== $value) {
            throw new InvalidFileException("Row {$row}: {$column} is not a valid date/time.");
        }

        return $parsed->format(str_contains($format, 'H') ? 'Y-m-d H:i:s' : 'Y-m-d');
    }

    public static function boolean(?string $value, int $row, string $column): ?bool
    {
        return match (strtolower(trim((string) $value))) {
            '' => null,
            'true' => true,
            'false' => false,
            default => throw new InvalidFileException("Row {$row}: {$column} is not true or false."),
        };
    }
}
