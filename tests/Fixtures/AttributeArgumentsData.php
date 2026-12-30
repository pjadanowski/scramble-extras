<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Spatie\LaravelData\Attributes\Validation as V;
use Spatie\LaravelData\Support\Validation\References\FieldReference;

/**
 * Attribute arguments in every form PHP and laravel-data accept.
 */
class AttributeArgumentsData
{
    #[V\Min(value: 3), V\Max(value: 9)]
    public string $namedBounds;

    #[V\Between(max: 8, min: 2)]
    public string $namedOutOfOrder;

    #[V\Regex(pattern: '/^[a-z]+$/')]
    public string $namedRegex;

    #[V\Enum(enum: StatusEnum::class)]
    public string $namedEnum;

    #[V\Enum(StatusEnum::class, only: [StatusEnum::Active])]
    public string $enumOnly;

    #[V\Enum(StatusEnum::class, except: [StatusEnum::Active])]
    public string $enumExcept;

    #[V\GreaterThan(0), V\Max(10), V\IntegerType]
    public int $boundsBeforeType;

    #[V\RequiredWith(new FieldReference('email'), 'phone')]
    public string $requiredWithReference;

    #[V\Same(new FieldReference('password'))]
    public string $sameReference;

    #[V\GreaterThan('start')]
    public int $greaterThanField;

    #[V\LessThanOrEqualTo(new FieldReference('limit'))]
    public int $lessThanField;

    /**
     * @example * /5 * * * *
     *
     * @default a*b
     */
    public string $exampleWithStars;

    /** @example true */
    public string $exampleBooleanLookingString;

    /** @example ["a", "b"] */
    public array $exampleList;
}
