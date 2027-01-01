<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use RuntimeException;
use Spatie\LaravelData\Attributes\PropertyForMorph;
use Spatie\LaravelData\Contracts\PropertyMorphableData;
use Spatie\LaravelData\Data;

/**
 * Two properties decide, and morph() rejects what it does not know.
 */
abstract class MediaData extends Data implements PropertyMorphableData
{
    public function __construct(
        #[PropertyForMorph]
        public string $kind,
        #[PropertyForMorph]
        public int $version,
    ) {}

    public static function morph(array $properties): ?string
    {
        return match ([$properties['kind'], $properties['version']]) {
            ['upload', 1] => UploadData::class,
            ['remote', 1], ['remote', 2] => RemoteData::class,
            default => throw new RuntimeException('Unknown media.'),
        };
    }
}
