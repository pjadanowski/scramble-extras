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
use Illuminate\Support\Arr;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation as V;
use Spatie\LaravelData\Support\Validation\References\FieldReference;

/**
 * Translates every spatie/laravel-data validation attribute into one of:
 *  - an OpenAPI schema field (format, pattern, enum, minLength/maxLength,
 *    minimum/maximum, exclusiveMinimum/Maximum, multipleOf, contentMediaType,
 *    nullable),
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

    /**
     * @param  list<class-string>  $except  attributes to leave out
     */
    public function analyze(ReflectionProperty $property, OpenApiType $type, array $except = []): AttributeAnalysis
    {
        $analysis = new AttributeAnalysis($type);
        $analysis->isFile = $this->isFileProperty($property);

        $attributes = array_filter(
            $property->getAttributes(),
            fn (ReflectionAttribute $attribute) => ! in_array($attribute->getName(), $except, true),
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
     * The attribute's arguments by position. Named arguments are put at the
     * position of their constructor parameter; extra ones (collected by a
     * variadic parameter) come last.
     *
     * @param  ReflectionAttribute<object>  $attribute
     * @return array<int, mixed>
     */
    protected function arguments(ReflectionAttribute $attribute): array
    {
        $arguments = $attribute->getArguments();

        if (array_is_list($arguments) || ! class_exists($attribute->getName())) {
            return $arguments;
        }

        $parameters = (new ReflectionClass($attribute->getName()))->getConstructor()?->getParameters() ?? [];
        foreach ($parameters as $position => $parameter) {
            if (array_key_exists($parameter->getName(), $arguments)) {
                $arguments[$position] = $arguments[$parameter->getName()];
                unset($arguments[$parameter->getName()]);
            }
        }

        $named = array_filter($arguments, 'is_string', ARRAY_FILTER_USE_KEY);
        $positional = array_diff_key($arguments, $named);
        ksort($positional);

        foreach ($named as $value) {
            $positional[] = $value;
        }

        return $positional;
    }

    /**
     * @param  ReflectionAttribute<object>  $attribute
     */
    protected function dispatch(ReflectionAttribute $attribute, AttributeAnalysis $a): void
    {
        $name = $attribute->getName();
        $args = $this->arguments($attribute);

        match ($name) {
            // --- Formats -----------------------------------------------------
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

            // --- Numeric / length bounds -------------------------------------
            V\Min::class => $this->applyMin($a, $args[0] ?? null),
            V\Max::class => $this->applyMax($a, $args[0] ?? null),
            V\Between::class => $this->applyBetween($a, $args),
            V\Size::class => $this->applySize($a, $args[0] ?? null),
            V\GreaterThan::class => $this->applyComparison($a, 'min', $args[0] ?? null, exclusive: true),
            V\GreaterThanOrEqualTo::class => $this->applyComparison($a, 'min', $args[0] ?? null, exclusive: false),
            V\LessThan::class => $this->applyComparison($a, 'max', $args[0] ?? null, exclusive: true),
            V\LessThanOrEqualTo::class => $this->applyComparison($a, 'max', $args[0] ?? null, exclusive: false),
            V\MultipleOf::class => $this->applyMultipleOf($a, $args[0] ?? null),

            // --- Digits (numeric strings) ------------------------------------
            V\Digits::class => $this->applyDigits($a, $args[0] ?? null),
            V\DigitsBetween::class => $this->applyDigitsBetween($a, $args[0] ?? null, $args[1] ?? null),
            V\MinDigits::class => $this->applyMinDigits($a, $args[0] ?? null),
            V\MaxDigits::class => $this->applyMaxDigits($a, $args[0] ?? null),

            // --- Patterns ---------------------------------------------------
            // The alpha rules accept letters of any alphabet.
            V\Regex::class => $this->applyRegex($a, $args[0] ?? null),
            V\NotRegex::class => $a->addNote('Must not match pattern '.$this->stringify($args[0] ?? null)),
            V\Alpha::class => $this->applyPattern($a, '^[\\p{L}\\p{M}]+$'),
            V\AlphaDash::class => $this->applyPattern($a, '^[\\p{L}\\p{M}\\p{N}_-]+$'),
            V\AlphaNumeric::class => $this->applyPattern($a, '^[\\p{L}\\p{M}\\p{N}]+$'),
            V\Lowercase::class => $this->applyPattern($a, '^[^A-Z]*$'),
            V\Uppercase::class => $this->applyPattern($a, '^[^a-z]*$'),
            V\StartsWith::class => $this->applyPattern($a, '^('.$this->joinAlternatives(Arr::flatten($args)).')'),
            V\EndsWith::class => $this->applyPattern($a, '('.$this->joinAlternatives(Arr::flatten($args)).')$'),
            V\DoesntStartWith::class => $a->addNote('Must not start with: '.$this->listOf($args)),
            V\DoesntEndWith::class => $a->addNote('Must not end with: '.$this->listOf($args)),

            // --- Enums ------------------------------------------------------
            V\In::class => $this->applyEnum($a, $args),
            V\NotIn::class => $a->addNote('Must not be one of: '.implode(', ', $this->scalarize($args))),
            V\InArray::class => $a->addNote('Must exist in field '.$this->stringify($args[0] ?? null)),
            V\Enum::class => $this->applyEnumClass($a, $args[0] ?? null, $args[2] ?? null, $args[3] ?? null),

            // --- Type reinforcement -----------------------------------------
            V\StringType::class => $this->ensureType($a, OpenApiStringType::class),
            V\IntegerType::class => $this->ensureType($a, OpenApiIntegerType::class),
            V\Numeric::class => $this->ensureType($a, OpenApiNumberType::class),
            V\BooleanType::class => $this->ensureType($a, OpenApiBooleanType::class),
            V\ArrayType::class,
            V\ListType::class => $this->ensureType($a, OpenApiArrayType::class),

            // --- Booleans / acceptance --------------------------------------
            V\Accepted::class => $this->applyAccepted($a, true),
            V\Declined::class => $this->applyAccepted($a, false),
            V\AcceptedIf::class => $a->addNote('Must be accepted when '.$this->stringify($args[0] ?? null).' = '.$this->stringify($args[1] ?? null)),
            V\DeclinedIf::class => $a->addNote('Must be declined when '.$this->stringify($args[0] ?? null).' = '.$this->stringify($args[1] ?? null)),

            // --- Files ------------------------------------------------------
            V\File::class => $this->applyContentMedia($a, 'application/octet-stream'),
            V\Image::class => $this->applyContentMedia($a, 'image/*'),
            V\Mimes::class => $a->addNote('Allowed file extensions: '.$this->listOf($args)),
            V\MimeTypes::class => $a->addNote('Allowed mime types: '.$this->listOf($args)),
            V\Dimensions::class => $a->addNote('Image dimension constraints apply.'),

            // --- Required / presence ---------------------------------------
            V\Required::class => $a->forceRequired = true,
            V\Sometimes::class => $a->forceRequired = false,
            V\Filled::class => $a->addNote('Must not be empty when present.'),
            V\Present::class => $this->applyPresent($a),
            V\RequiredIf::class => $a->addNote('Required when '.$this->stringify($args[0] ?? null).' = '.$this->listOf(array_slice($args, 1), '|')),
            V\RequiredUnless::class => $a->addNote('Required unless '.$this->stringify($args[0] ?? null).' = '.$this->listOf(array_slice($args, 1), '|')),
            V\RequiredWith::class => $a->addNote('Required with: '.$this->listOf($args)),
            V\RequiredWithAll::class => $a->addNote('Required when all present: '.$this->listOf($args)),
            V\RequiredWithout::class => $a->addNote('Required without: '.$this->listOf($args)),
            V\RequiredWithoutAll::class => $a->addNote('Required when none present: '.$this->listOf($args)),
            V\RequiredArrayKeys::class => $a->addNote('Must contain keys: '.$this->listOf($args)),

            // --- Prohibited / exclude --------------------------------------
            V\Prohibited::class => $a->addNote('Must not be present.'),
            V\ProhibitedIf::class => $a->addNote('Prohibited when '.$this->stringify($args[0] ?? null).' = '.$this->listOf(array_slice($args, 1), '|')),
            V\ProhibitedUnless::class => $a->addNote('Prohibited unless '.$this->stringify($args[0] ?? null).' = '.$this->listOf(array_slice($args, 1), '|')),
            V\Prohibits::class => $a->addNote('Prohibits: '.$this->listOf($args)),
            V\Exclude::class => $a->addNote('Excluded from the payload.'),
            V\ExcludeIf::class,
            V\ExcludeUnless::class,
            V\ExcludeWith::class,
            V\ExcludeWithout::class => $a->addNote('Conditionally excluded.'),

            // --- Cross-field / DB ------------------------------------------
            V\Confirmed::class => $a->addNote('Must be confirmed by a matching `_confirmation` field.'),
            V\Same::class => $a->addNote('Must equal field '.$this->stringify($args[0] ?? null).'.'),
            V\Different::class => $a->addNote('Must differ from field '.$this->stringify($args[0] ?? null).'.'),
            V\CurrentPassword::class => $a->addNote('Must match the authenticated user\'s current password.'),
            V\Exists::class => $a->addNote('Must exist in `'.$this->stringify($args[0] ?? '').'`.'),
            V\Unique::class => $a->addNote('Must be unique in `'.$this->stringify($args[0] ?? '').'`.'),
            // Not uniqueItems: on a non-wildcard property Laravel's `distinct`
            // doesn't enforce unique items, and it compares loosely.
            V\Distinct::class => $a->addNote('All array items must be distinct.'),

            // --- Dates ------------------------------------------------------
            V\After::class => $a->addNote('Must be after '.$this->stringify($args[0] ?? null).'.'),
            V\AfterOrEqual::class => $a->addNote('Must be on or after '.$this->stringify($args[0] ?? null).'.'),
            V\Before::class => $a->addNote('Must be before '.$this->stringify($args[0] ?? null).'.'),
            V\BeforeOrEqual::class => $a->addNote('Must be on or before '.$this->stringify($args[0] ?? null).'.'),
            V\DateEquals::class => $a->addNote('Must equal date '.$this->stringify($args[0] ?? null).'.'),

            // --- Misc -------------------------------------------------------
            V\Nullable::class => $a->type->nullable(true),
            V\Bail::class => null, // validation flow only
            default => null,
        };
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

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
            $this->applyMin($a, $args[0] ?? 12);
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
     * PHP date formats that correspond to an OpenAPI/JSON Schema format.
     */
    private const DATE_FORMATS = [
        'Y-m-d' => 'date',
        'Y-m-d\\TH:i:sP' => 'date-time',
        'Y-m-d\\TH:i:sp' => 'date-time',
        'Y-m-d\\TH:i:s.vP' => 'date-time',
        'Y-m-d\\TH:i:s.uP' => 'date-time',
        'c' => 'date-time',
        // No 'H:i:s' => 'time': RFC 3339 `time` requires a UTC offset.
    ];

    /**
     * @param  array<int, mixed>  $args
     */
    protected function applyDateFormat(AttributeAnalysis $a, array $args): void
    {
        $note = $this->describeDateFormats($a->type, Arr::flatten($args));

        if ($note !== null) {
            $a->addNote($note);
        }
    }

    /**
     * Documents values written or accepted in the given PHP date formats:
     * one format with an OpenAPI equivalent becomes that `format`; anything
     * else clears the format the base type carries (Scramble documents
     * Carbon as date-time, which would contradict it) and returns a note.
     *
     * @param  array<int, mixed>  $formats
     */
    public function describeDateFormats(OpenApiType $type, array $formats): ?string
    {
        // A leading "!" (reset unparsed fields) doesn't change the output.
        $formats = array_values(array_map(
            fn (string $format) => ltrim($format, '!'),
            array_filter($formats, 'is_string'),
        ));

        if ($formats === []) {
            return null;
        }

        if (count($formats) === 1 && isset(self::DATE_FORMATS[$formats[0]])) {
            $type->format(self::DATE_FORMATS[$formats[0]]);

            return null;
        }

        $type->format('');

        return 'Date format: '.implode(' or ', array_map(fn ($f) => "`$f`", $formats)).' (PHP date format).';
    }

    protected function applyMin(AttributeAnalysis $a, mixed $value): void
    {
        $this->applyBound($a, 'min', $value);
    }

    protected function applyMax(AttributeAnalysis $a, mixed $value): void
    {
        $this->applyBound($a, 'max', $value);
    }

    /**
     * Laravel's size rules count kilobytes of a file, items of an array and
     * characters of a string, and compare the value of a number.
     *
     * @param  'min'|'max'  $bound
     */
    protected function applyBound(AttributeAnalysis $a, string $bound, mixed $value): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $value = $value + 0;
        $type = $a->type;

        if ($a->isFile) {
            $a->addNote(($bound === 'min' ? 'Minimum' : 'Maximum')." file size: {$value} kilobytes.");

            return;
        }

        if ($type instanceof OpenApiArrayType || $type instanceof OpenApiStringType) {
            $value = (int) $value;
        } elseif (! $type instanceof OpenApiNumberType) {
            return;
        }

        $bound === 'min' ? $type->setMin($value) : $type->setMax($value);
    }

    /**
     * #[GreaterThan] and its siblings compare with a number, which becomes a
     * bound, or with another field, which is described in a note.
     *
     * @param  'min'|'max'  $bound
     */
    protected function applyComparison(AttributeAnalysis $a, string $bound, mixed $value, bool $exclusive): void
    {
        if (is_numeric($value)) {
            $exclusive ? $this->applyExclusiveBound($a, $bound, $value) : $this->applyBound($a, $bound, $value);

            return;
        }

        $field = $this->stringify($value);
        if ($field !== '') {
            $comparison = ($bound === 'min' ? 'greater' : 'less').' than'.($exclusive ? '' : ' or equal to');
            $a->addNote("Must be {$comparison} field {$field}.");
        }
    }

    /**
     * @param  array<int, mixed>  $args
     */
    protected function applyBetween(AttributeAnalysis $a, array $args): void
    {
        $this->applyMin($a, $args[0] ?? null);
        $this->applyMax($a, $args[1] ?? null);
    }

    protected function applySize(AttributeAnalysis $a, mixed $value): void
    {
        $this->applyMin($a, $value);
        $this->applyMax($a, $value);
    }

    /**
     * @param  'min'|'max'  $bound
     */
    protected function applyExclusiveBound(AttributeAnalysis $a, string $bound, mixed $value): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $type = $a->type;

        // A length or an item count is whole: more than 3 is at least 4.
        if (! $a->isFile && ($type instanceof OpenApiStringType || $type instanceof OpenApiArrayType)) {
            $this->applyBound($a, $bound, $bound === 'min' ? floor($value + 0) + 1 : max(0, ceil($value + 0) - 1));

            return;
        }

        if (! ($type instanceof OpenApiNumberType)) {
            return;
        }

        $rich = $this->upgradeNumber($a, $type);
        $bound === 'min'
            ? $rich->setExclusiveMin($value + 0)
            : $rich->setExclusiveMax($value + 0);
    }

    protected function applyMultipleOf(AttributeAnalysis $a, mixed $value): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $type = $a->type;
        if (! ($type instanceof OpenApiNumberType)) {
            return;
        }

        $this->upgradeNumber($a, $type)->setMultipleOf($value + 0);
    }

    protected function upgradeNumber(AttributeAnalysis $a, OpenApiNumberType $current): ConstrainedNumberType
    {
        if ($current instanceof ConstrainedNumberType) {
            return $current;
        }

        $rich = new ConstrainedNumberType($current->type);
        $rich->setMin($current->min);
        $rich->setMax($current->max);
        $rich->addProperties($current);
        $rich->format($current->format);
        $a->type = $rich;

        return $rich;
    }

    protected function applyDigits(AttributeAnalysis $a, mixed $count): void
    {
        if (! is_numeric($count)) {
            return;
        }

        $this->applyDigitsBetween($a, $count, $count);
    }

    /**
     * On an integer, a digit count bounds the value (3 digits: 100-999); on
     * a string, it bounds the length and the characters.
     */
    protected function applyDigitsBetween(AttributeAnalysis $a, mixed $min, mixed $max): void
    {
        if (! is_numeric($min) || ! is_numeric($max)) {
            return;
        }

        $min = (int) $min;
        $max = (int) $max;

        if ($this->isInteger($a->type)) {
            $this->applyMinDigits($a, $min);
            $this->applyMaxDigits($a, $max);

            return;
        }

        if ($a->type instanceof OpenApiStringType) {
            $a->type->setMin($min);
            $a->type->setMax($max);
        }

        $this->applyPattern($a, $min === $max ? '^\\d{'.$min.'}$' : '^\\d{'.$min.','.$max.'}$');
    }

    protected function applyMinDigits(AttributeAnalysis $a, mixed $count): void
    {
        if (! is_numeric($count)) {
            return;
        }

        if ($this->isInteger($a->type)) {
            $a->type->setMin($this->smallestWithDigits((int) $count) ?? $a->type->min);
        } elseif ($a->type instanceof OpenApiStringType) {
            $a->type->setMin((int) $count);
        }
    }

    protected function applyMaxDigits(AttributeAnalysis $a, mixed $count): void
    {
        if (! is_numeric($count)) {
            return;
        }

        if ($this->isInteger($a->type)) {
            $a->type->setMax($this->largestWithDigits((int) $count) ?? $a->type->max);
        } elseif ($a->type instanceof OpenApiStringType) {
            $a->type->setMax((int) $count);
        }
    }

    /**
     * An int property stays `type: integer` after #[GreaterThan]/#[MultipleOf]
     * upgrade it to ConstrainedNumberType, which is not an IntegerType.
     */
    protected function isInteger(OpenApiType $type): bool
    {
        return $type instanceof OpenApiIntegerType
            || ($type instanceof OpenApiNumberType && $type->type === 'integer');
    }

    /**
     * Null when the number doesn't fit in an integer, which then can't break
     * the bound either.
     */
    protected function smallestWithDigits(int $digits): ?int
    {
        $smallest = $digits <= 1 ? 0 : 10 ** ($digits - 1);

        return is_int($smallest) ? $smallest : null;
    }

    protected function largestWithDigits(int $digits): ?int
    {
        $next = 10 ** max($digits, 1);

        return is_int($next) ? $next - 1 : null;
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

        $values = array_map(fn (mixed $value) => $this->enumValue($type, $value), $this->scalarize($args));

        if ($values !== []) {
            $type->enum(array_values(array_unique($values, SORT_REGULAR)));
        }
    }

    /**
     * Laravel's `in` compares loosely, but a JSON Schema enum doesn't: 1 is
     * never valid for `type: string`.
     */
    protected function enumValue(OpenApiType $type, mixed $value): mixed
    {
        return match (true) {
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

        $a->type->enum(array_values(array_map(fn (\BackedEnum $case) => $case->value, $cases)));
    }

    protected function applyPattern(AttributeAnalysis $a, mixed $pattern): void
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
     * A PCRE pattern becomes a JSON Schema `pattern` when it can be carried
     * over as is: delimiters are dropped, but modifiers (`/i`, `/u`, ...)
     * can't be expressed there, so a pattern with modifiers is described in
     * a note instead of being documented with a different meaning.
     */
    protected function applyRegex(AttributeAnalysis $a, mixed $regex): void
    {
        if (! is_string($regex) || $regex === '') {
            return;
        }

        $closing = ['{' => '}', '(' => ')', '[' => ']', '<' => '>'];
        $open = $regex[0];
        $close = $closing[$open] ?? $open;
        $end = strrpos($regex, $close);

        if (ctype_alnum($open) || $open === '\\' || $end === false || $end === 0) {
            $this->applyPattern($a, $regex);

            return;
        }

        $pattern = substr($regex, 1, $end - 1);
        $modifiers = substr($regex, $end + 1);

        if ($modifiers !== '') {
            $a->addNote("Must match pattern `{$regex}`.");

            return;
        }

        $this->applyPattern($a, $this->withoutNeedlessEscapes($pattern));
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
    protected function joinAlternatives(array $values): string
    {
        return implode('|', array_map(
            fn ($v) => $this->withoutNeedlessEscapes(preg_quote((string) $v)),
            array_filter($values, fn ($v) => is_scalar($v)),
        ));
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, scalar>
     */
    protected function scalarize(array $values): array
    {
        $out = [];
        foreach (Arr::flatten($values) as $v) {
            if ($v instanceof \BackedEnum) {
                $out[] = $v->value;
            } elseif ($v instanceof \UnitEnum) {
                $out[] = $v->name;
            } elseif (is_scalar($v)) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function listOf(array $values, string $separator = ', '): string
    {
        return implode($separator, array_map($this->stringify(...), Arr::flatten($values)));
    }

    protected function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if ($value instanceof FieldReference) {
            return $value->name;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return '';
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
            return $this->isInteger($type) ? (int) $raw : (float) $raw;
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
