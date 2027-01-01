<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Illuminate\Support\Arr;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation\DateFormat;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithCastAndTransformer;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;

/**
 * The format a date property is written or read in.
 */
class PropertyDateFormat
{
    /**
     * laravel-data writes dates with DateTimeInterfaceTransformer and reads
     * them with DateTimeInterfaceCast, in the format given to
     * #[WithTransformer] / #[WithCast] or else config('data.date_format').
     * Output uses one format (the first); input accepts any of them. Only
     * applies to properties Scramble typed as date-time (DateTimeInterface)
     * and not to custom transformers/casts, whose output we can't know. On
     * input, a #[DateFormat] validation attribute already said it.
     */
    public function apply(ReflectionProperty $property, AttributeAnalysis $analysis, bool $input): void
    {
        if (! self::isDate($analysis->type) || ($input && $property->getAttributes(DateFormat::class) !== [])) {
            return;
        }

        $formats = $this->formatsOf($property, $input);
        $note = $formats === null ? null : DateFormats::describe($analysis->type, $input ? $formats : array_slice($formats, 0, 1));

        if ($note !== null) {
            $analysis->addNote($note);
        }
    }

    public static function isDate(OpenApiType $type): bool
    {
        return $type instanceof OpenApiStringType && $type->format === 'date-time';
    }

    /**
     * Null when a custom class reads or writes the date.
     *
     * @return list<mixed>|null
     */
    protected function formatsOf(ReflectionProperty $property, bool $input): ?array
    {
        // Always a custom class: laravel-data has none that does both.
        if ($property->getAttributes(WithCastAndTransformer::class) !== []) {
            return null;
        }

        [$attribute, $expected] = $input
            ? [WithCast::class, DateTimeInterfaceCast::class]
            : [WithTransformer::class, DateTimeInterfaceTransformer::class];

        $arguments = ($property->getAttributes($attribute)[0] ?? null)?->getArguments();
        $class = $arguments === null ? $expected : ($arguments[0] ?? $arguments['castClass'] ?? $arguments['transformerClass'] ?? null);

        if (! is_string($class) || ! is_a($class, $expected, true)) {
            return null;
        }

        return array_values(Arr::wrap($arguments['format'] ?? $arguments[1] ?? config('data.date_format')));
    }
}
