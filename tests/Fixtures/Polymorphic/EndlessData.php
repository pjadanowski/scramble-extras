<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use Spatie\LaravelData\Attributes\PropertyForMorph;
use Spatie\LaravelData\Contracts\PropertyMorphableData;
use Spatie\LaravelData\Data;

/**
 * Has too many combinations of values to ask about.
 */
abstract class EndlessData extends Data implements PropertyMorphableData
{
    public const VALUES = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'];

    public function __construct(
        #[PropertyForMorph]
        public string $one,
        #[PropertyForMorph]
        public string $two,
        #[PropertyForMorph]
        public string $three,
    ) {}

    public static function morph(array $properties): ?string
    {
        return null;
    }
}
