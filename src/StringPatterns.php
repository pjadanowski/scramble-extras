<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;

/**
 * Puts the patterns of validation attributes on a string schema.
 */
class StringPatterns
{
    public function apply(AttributeAnalysis $a, mixed $pattern): void
    {
        if (! is_string($pattern) || $pattern === '') {
            return;
        }

        $type = $a->type;
        if (! ($type instanceof OpenApiStringType)) {
            return;
        }

        // A schema has one `pattern`: a second one goes into a note, so that
        // neither is lost.
        if ($type instanceof PatternedStringType && $type->pattern !== null) {
            if ($type->pattern !== $pattern) {
                $a->addNote("Must also match pattern `{$pattern}`.");
            }

            return;
        }

        $patterned = $type instanceof PatternedStringType
            ? $type
            : (new PatternedStringType)
                ->setMin($type->min)
                ->setMax($type->max)
                ->addProperties($type);

        if (! ($type instanceof PatternedStringType)) {
            $patterned->format($type->format);
        }

        $patterned->setPattern($pattern);
        $a->type = $patterned;
    }

    /**
     * A PCRE pattern becomes a JSON Schema `pattern` when it can be carried
     * over as is: delimiters are dropped, but modifiers (`/i`, `/u`, ...)
     * can't be expressed there, so a pattern with modifiers is described in
     * a note instead of being documented with a different meaning.
     */
    public function applyRegex(AttributeAnalysis $a, mixed $regex): void
    {
        if (! is_string($regex) || $regex === '') {
            return;
        }

        $closing = ['{' => '}', '(' => ')', '[' => ']', '<' => '>'];
        $open = $regex[0];
        $close = $closing[$open] ?? $open;
        $end = strrpos($regex, $close);

        if (ctype_alnum($open) || $open === '\\' || $end === false || $end === 0) {
            $this->apply($a, $regex);

            return;
        }

        $pattern = substr($regex, 1, $end - 1);
        $modifiers = substr($regex, $end + 1);

        if ($modifiers !== '') {
            $a->addNote("Must match pattern `{$regex}`.");

            return;
        }

        $this->apply($a, $this->withoutNeedlessEscapes($pattern));
    }

    /**
     * PCRE lets any punctuation be escaped (`\-`, `\@`). JSON Schema patterns
     * are ECMAScript ones, where validators reject the escapes that mean
     * nothing. `\-` means something only inside a character class.
     */
    protected function withoutNeedlessEscapes(string $pattern): string
    {
        $result = '';
        $inClass = false;

        for ($i = 0, $length = strlen($pattern); $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $next = $pattern[++$i];
                $needless = str_contains('#@%&_=:;!<>,"\'~` ', $next) || ($next === '-' && ! $inClass);
                $result .= $needless ? $next : $char.$next;

                continue;
            }

            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            }

            $result .= $char;
        }

        return $result;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public function alternatives(array $values): string
    {
        return implode('|', array_map(
            fn ($v) => $this->withoutNeedlessEscapes(preg_quote((string) $v)),
            array_filter($values, fn ($v) => is_scalar($v)),
        ));
    }
}
