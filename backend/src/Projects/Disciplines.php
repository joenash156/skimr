<?php

declare(strict_types=1);

namespace App\Projects;

/**
 * Discipline names (the `disciplines` table): trimmed, single-spaced, at most
 * 80 characters, unique by a case-insensitive slug, at most 5 per project.
 */
final class Disciplines
{
    public const MAX = 5;
    public const MAX_LENGTH = 80;
    /** The separator used when a query returns a project's names in one column. */
    public const SEPARATOR = "\x1F";

    public static function clean(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, self::MAX_LENGTH);
    }

    public static function slug(string $name): string
    {
        return mb_strtolower(self::clean($name));
    }

    /**
     * Validates a list from the API: null when it isn't a list of non-empty
     * strings of at most 80 characters; otherwise the names, duplicates removed.
     *
     * @return list<string>|null
     */
    public static function fromInput(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX) {
            return null;
        }
        $names = [];
        foreach ($value as $name) {
            if (!is_string($name) || mb_strlen(trim($name)) > self::MAX_LENGTH || self::clean($name) === '') {
                return null;
            }
            $names[self::slug($name)] ??= self::clean($name);
        }

        return array_values($names);
    }

    /** @return list<string> */
    public static function fromColumn(mixed $value): array
    {
        return is_string($value) && $value !== '' ? explode(self::SEPARATOR, $value) : [];
    }
}
