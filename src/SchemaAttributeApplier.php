<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType as OpenApiBooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\NumberType as OpenApiNumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType as OpenApiUnknownType;
use Illuminate\Support\Arr;
use ReflectionAttribute;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation as V;

/**
 * Translates every spatie/laravel-data validation attribute into one of:
 *  - an OpenAPI schema field (format, pattern, enum, minLength/maxLength,
 *    minimum/maximum, exclusiveMinimum/Maximum, multipleOf, contentMediaType),
 *  - a `required[]` override (`#[Required]` forces required, `#[Sometimes]`
 *    forces non-required),
 *  - or a constraint note appended to the property description (for things
 *    OpenAPI can't express natively, like `#[Same]`, `#[Confirmed]`,
 *    `#[Exists]`, conditional Required*, etc.).
 *
 * Also reads `@example`/`@default` from the property phpdoc.
 */
class SchemaAttributeApplier
{
    /**
     * Attributes that decide the type. They are applied first, because the
     * others mean different things per type: like Laravel's rules, #[Min] is
     * a length on a string and a value on a number, in whatever order the
     * attributes are written.
     */
    private const TYPE_ATTRIBUTES = [
        V\StringType::class,
        V\IntegerType::class,
        V\Numeric::class,
        V\BooleanType::class,
        V\ArrayType::class,
        V\ListType::class,
    ];

    protected StringPatterns $patterns;

    protected SizeConstraints $sizes;

    public function __construct()
    {
        $this->patterns = new StringPatterns;
        $this->sizes = new SizeConstraints($this->patterns);
    }

    /**
     * @param  list<class-string>  $except  attributes to leave out, with their subclasses
     */
    public function analyze(ReflectionProperty $property, OpenApiType $type, array $except = []): AttributeAnalysis
    {
        $analysis = new AttributeAnalysis($type);
        $analysis->isFile = $this->isFileProperty($property);

        $attributes = array_filter(
            $property->getAttributes(),
            fn (ReflectionAttribute $attribute) => array_filter($except, fn (string $class) => is_a($attribute->getName(), $class, true)) === [],
        );

        // Stable: attributes keep their order within both groups.
        usort($attributes, fn (ReflectionAttribute $a, ReflectionAttribute $b) => in_array($b->getName(), self::TYPE_ATTRIBUTES, true)
            <=> in_array($a->getName(), self::TYPE_ATTRIBUTES, true));

        foreach ($attributes as $attribute) {
            $this->dispatch($attribute, $analysis);
        }

        return $analysis;
    }

    public function applyExamplesFromPhpDoc(ReflectionProperty $property, OpenApiType $type): void
    {
        $doc = (string) ($property->getDocComment() ?: '');
        if ($doc === '') {
            return;
        }

        $examples = array_map(fn (string $value) => $this->coerceValue($type, $value), PhpDocTags::values($doc, 'example'));
        if (count($examples) === 1) {
            $type->example($examples[0]);
        } elseif ($examples !== []) {
            $type->examples($examples);
        }

        $default = PhpDocTags::first($doc, 'default');
        if ($default !== null) {
            $type->default($this->coerceValue($type, $default));
        }
    }

    /**
     * @param  ReflectionAttribute<object>  $attribute
     */
    protected function dispatch(ReflectionAttribute $attribute, AttributeAnalysis $a): void
    {
        $args = AttributeValues::of($attribute);

        match ($attribute->getName()) {
            // Formats
            V\Email::class => $this->setFormat($a, 'email'),
            V\Url::class,
            V\ActiveUrl::class => $this->setFormat($a, 'uri'),
            V\Uuid::class => $this->setFormat($a, 'uuid'),
            V\Ulid::class => $this->setFormat($a, 'ulid'),
            V\IP::class => $this->setFormat($a, 'ip'),
            V\IPv4::class => $this->setFormat($a, 'ipv4'),
            V\IPv6::class => $this->setFormat($a, 'ipv6'),
            V\MacAddress::class => $this->setFormat($a, 'mac'),
            V\Json::class => $this->setFormat($a, 'json'),
            V\Date::class => $this->setFormat($a, 'date'),
            V\Timezone::class => $this->setFormat($a, 'timezone'),
            V\Password::class => $this->applyPassword($a, $args),
            V\DateFormat::class => $this->applyDateFormat($a, $args),

            // Numeric / length bounds
            V\Min::class => $this->sizes->min($a, $args[0] ?? null),
            V\Max::class => $this->sizes->max($a, $args[0] ?? null),
            V\Between::class => $this->sizes->between($a, $args),
            V\Size::class => $this->sizes->size($a, $args[0] ?? null),
            V\GreaterThan::class => $this->sizes->comparison($a, 'min', $args[0] ?? null, exclusive: true),
            V\GreaterThanOrEqualTo::class => $this->sizes->comparison($a, 'min', $args[0] ?? null, exclusive: false),
            V\LessThan::class => $this->sizes->comparison($a, 'max', $args[0] ?? null, exclusive: true),
            V\LessThanOrEqualTo::class => $this->sizes->comparison($a, 'max', $args[0] ?? null, exclusive: false),
            V\MultipleOf::class => $this->sizes->multipleOf($a, $args[0] ?? null),

            // Digits (numeric strings)
            V\Digits::class => $this->sizes->digits($a, $args[0] ?? null),
            V\DigitsBetween::class => $this->sizes->digitsBetween($a, $args[0] ?? null, $args[1] ?? null),
            V\MinDigits::class => $this->sizes->minDigits($a, $args[0] ?? null),
            V\MaxDigits::class => $this->sizes->maxDigits($a, $args[0] ?? null),

            // Patterns
            // The alpha rules accept letters of any alphabet.
            V\Regex::class => $this->patterns->applyRegex($a, $args[0] ?? null),
            V\Alpha::class => $this->patterns->apply($a, '^[\\p{L}\\p{M}]+$'),
            V\AlphaDash::class => $this->patterns->apply($a, '^[\\p{L}\\p{M}\\p{N}_-]+$'),
            V\AlphaNumeric::class => $this->patterns->apply($a, '^[\\p{L}\\p{M}\\p{N}]+$'),
            V\Lowercase::class => $this->patterns->apply($a, '^[^A-Z]*$'),
            V\Uppercase::class => $this->patterns->apply($a, '^[^a-z]*$'),
            V\StartsWith::class => $this->patterns->apply($a, '^('.$this->patterns->alternatives(Arr::flatten($args)).')'),
            V\EndsWith::class => $this->patterns->apply($a, '('.$this->patterns->alternatives(Arr::flatten($args)).')$'),

            // Enums
            V\In::class => $this->applyEnum($a, $args),
            V\Enum::class => $this->applyEnumClass($a, $args[0] ?? null, $args[2] ?? null, $args[3] ?? null),

            // Type reinforcement
            V\StringType::class => $this->ensureType($a, OpenApiStringType::class),
            V\IntegerType::class => $this->ensureType($a, OpenApiIntegerType::class),
            V\Numeric::class => $this->ensureType($a, OpenApiNumberType::class),
            V\BooleanType::class => $this->ensureType($a, OpenApiBooleanType::class),
            V\ArrayType::class,
            V\ListType::class => $this->ensureType($a, OpenApiArrayType::class),

            // Booleans / acceptance
            V\Accepted::class => $this->applyAccepted($a, true),
            V\Declined::class => $this->applyAccepted($a, false),

            // Files
            V\File::class => $this->applyContentMedia($a, 'application/octet-stream'),
            V\Image::class => $this->applyContentMedia($a, 'image/*'),

            // Required / presence
            V\Required::class => $a->forceRequired = true,
            V\Sometimes::class => $a->forceRequired = false,
            V\Present::class => $this->applyPresent($a),

            // No V\Nullable: on a type that doesn't allow null, laravel-data
            // still requires a value.
            default => $a->addNote(RuleDescriptions::describe($attribute->getName(), $args)),
        };
    }

    protected function setFormat(AttributeAnalysis $a, string $format): void
    {
        $a->type->format($format);
    }

    /**
     * The minimum length is 12 unless given. It is unknown when the rule comes
     * from elsewhere (`default: true`, a `rule` object, a reference).
     *
     * @param  array<int, mixed>  $args
     */
    protected function applyPassword(AttributeAnalysis $a, array $args): void
    {
        $this->setFormat($a, 'password');

        if (($args[7] ?? false) === false && ($args[8] ?? null) === null) {
            $this->sizes->min($a, $args[0] ?? 12);
        }

        $requirements = array_keys(array_filter([
            'letters' => $args[1] ?? false,
            'upper and lower case letters' => $args[2] ?? false,
            'numbers' => $args[3] ?? false,
            'symbols' => $args[4] ?? false,
        ], fn (mixed $value) => $value === true));

        if ($requirements !== []) {
            $a->addNote('Must contain: '.implode(', ', $requirements).'.');
        }
    }

    /**
     * The key has to be sent, even when its value may be null. #[Sometimes]
     * still wins, in whatever order the two are written.
     */
    protected function applyPresent(AttributeAnalysis $a): void
    {
        $a->forceRequired ??= true;
        $a->addNote('Must be present in the payload.');
    }

    /**
     * @param  array<int, mixed>  $args
     */
    protected function applyDateFormat(AttributeAnalysis $a, array $args): void
    {
        $note = DateFormats::describe($a->type, Arr::flatten($args));

        if ($note !== null) {
            $a->addNote($note);
        }
    }

    protected function isFileProperty(ReflectionProperty $property): bool
    {
        $type = $property->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : ($type ? [$type] : []);

        foreach ($types as $t) {
            if ($t instanceof \ReflectionNamedType && is_a($t->getName(), \SplFileInfo::class, true)) {
                return true;
            }
        }

        foreach ([V\File::class, V\Image::class, V\Mimes::class, V\MimeTypes::class, V\Dimensions::class] as $fileRule) {
            if ($property->getAttributes($fileRule) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    protected function applyEnum(AttributeAnalysis $a, array $args): void
    {
        // On an array, Laravel's `in` checks every item.
        $type = $a->type instanceof OpenApiArrayType && $a->type->items instanceof OpenApiType
            ? $a->type->items
            : $a->type;

        $values = array_map(fn (mixed $value) => $this->enumValue($type, $value), AttributeValues::scalarize($args));

        if ($values !== []) {
            $type->enum(array_values(array_unique($values, SORT_REGULAR)));
        }
    }

    /**
     * Laravel compares loosely, but a JSON Schema enum doesn't: 1 is
     * never valid for `type: string`.
     */
    protected function enumValue(OpenApiType $type, mixed $value): mixed
    {
        return match (true) {
            $type instanceof OpenApiUnknownType => $value,
            $type instanceof OpenApiStringType && (is_int($value) || is_float($value)) => (string) $value,
            $type instanceof OpenApiNumberType && is_string($value) && is_numeric($value) => $value + 0,
            default => $value,
        };
    }

    /**
     * Only the cases the rule accepts: `only` and `except` narrow the enum.
     */
    protected function applyEnumClass(AttributeAnalysis $a, mixed $enumClass, mixed $only = null, mixed $except = null): void
    {
        if (! is_string($enumClass) || ! is_a($enumClass, \BackedEnum::class, true)) {
            return;
        }

        $cases = array_filter(
            $enumClass::cases(),
            fn (\BackedEnum $case) => (! is_array($only) || $only === [] || in_array($case, $only, true))
                && (! is_array($except) || ! in_array($case, $except, true)),
        );

        $a->type->enum(array_values(array_map(fn (\BackedEnum $case) => $this->enumValue($a->type, $case->value), $cases)));
    }

    protected function applyContentMedia(AttributeAnalysis $a, string $mediaType): void
    {
        if ($a->type instanceof OpenApiStringType) {
            $a->type->contentMediaType($mediaType);
            $a->type->contentEncoding('binary');
        }
    }

    protected function applyAccepted(AttributeAnalysis $a, bool $value): void
    {
        if ($a->type instanceof OpenApiBooleanType) {
            $a->type->enum([$value]);

            return;
        }

        $a->addNote($value ? 'Must be accepted (true/yes/on/1).' : 'Must be declined (false/no/off/0).');
    }

    /**
     * The rule never knows more than an enum or a Data class does, and to
     * Laravel's `array` an object is an array too.
     *
     * @param  class-string<OpenApiType>  $targetClass
     */
    protected function ensureType(AttributeAnalysis $a, string $targetClass): void
    {
        if ($a->type instanceof $targetClass
            || $a->type instanceof Reference
            || ($a->type instanceof OpenApiObjectType && $targetClass === OpenApiArrayType::class)) {
            return;
        }

        $newType = new $targetClass;
        $newType->addProperties($a->type);
        $a->type = $newType;
    }

    /**
     * A PHPDoc value as the property's type: `true` stays text on a string,
     * and `["a"]` is a list on an array.
     */
    protected function coerceValue(OpenApiType $type, string $raw): mixed
    {
        if ($type instanceof OpenApiStringType) {
            return $raw;
        }
        if ($type instanceof OpenApiNumberType && is_numeric($raw)) {
            return SizeConstraints::isInteger($type) ? (int) $raw : (float) $raw;
        }
        if ($type instanceof OpenApiArrayType || $type instanceof OpenApiObjectType) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : $raw;
        }
        if (in_array(strtolower($raw), ['true', 'false'], true)) {
            return strtolower($raw) === 'true';
        }

        return $raw;
    }
}
