<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;

/**
 * Documents PHP date formats.
 */
class DateFormats
{
    /**
     * Ends the description of a date in a format OpenAPI has no name for.
     */
    public const NOTE = '(PHP date format).';

    /**
     * PHP date formats that correspond to an OpenAPI/JSON Schema format.
     */
    private const FORMATS = [
        'Y-m-d' => 'date',
        'Y-m-d\\TH:i:sP' => 'date-time',
        'Y-m-d\\TH:i:sp' => 'date-time',
        'Y-m-d\\TH:i:s.vP' => 'date-time',
        'Y-m-d\\TH:i:s.uP' => 'date-time',
        'c' => 'date-time',
        // No 'H:i:s' => 'time': RFC 3339 `time` requires a UTC offset.
    ];

    /**
     * Documents values written or accepted in the given PHP date formats:
     * one format with an OpenAPI equivalent becomes that `format`; anything
     * else clears the format the base type carries (Scramble documents
     * Carbon as date-time, which would contradict it) and returns a note.
     *
     * @param  array<int, mixed>  $formats
     */
    public static function describe(OpenApiType $type, array $formats): ?string
    {
        // A leading "!" (reset unparsed fields) doesn't change the output.
        $formats = array_values(array_map(
            fn (string $format) => ltrim($format, '!'),
            array_filter($formats, 'is_string'),
        ));

        if ($formats === []) {
            return null;
        }

        if (count($formats) === 1 && isset(self::FORMATS[$formats[0]])) {
            $type->format(self::FORMATS[$formats[0]]);

            return null;
        }

        $type->format('');

        return 'Date format: '.implode(' or ', array_map(fn ($f) => "`$f`", $formats)).' '.self::NOTE;
    }
}
