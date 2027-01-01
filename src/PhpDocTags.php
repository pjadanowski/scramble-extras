<?php

namespace PawelJadanowski\ScrambleExtras;

/**
 * Reads the values of single-line PHPDoc tags (`@example`, `@default`,
 * `@format`) from a raw doc comment, exactly as they were written.
 */
class PhpDocTags
{
    /**
     * @return list<string>
     */
    public static function values(string $doc, string $tag): array
    {
        // Not the end of an e-mail address in the text: `me@example com`.
        if (! preg_match_all('/(?<![^\s*])@'.preg_quote($tag, '/').'[ \t]+([^\r\n]+)/', $doc, $matches)) {
            return [];
        }

        // Only the comment's own closing marker is dropped: a value may
        // contain asterisks itself (a cron expression, a wildcard).
        $values = array_map(fn (string $value) => trim((string) preg_replace('/\s*\*+\/\s*$/', '', $value)), $matches[1]);

        return array_values(array_filter($values, fn (string $value) => $value !== ''));
    }

    public static function first(string $doc, string $tag): ?string
    {
        return self::values($doc, $tag)[0] ?? null;
    }
}
