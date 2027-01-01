<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\PropertyForMorph;
use Spatie\LaravelData\Contracts\PropertyMorphableData;
use Spatie\LaravelData\Data;

/**
 * Chosen by a string, with a class for everything else.
 */
abstract class NodeData extends Data implements PropertyMorphableData
{
    private const CLASSES = ['folder' => FolderData::class];

    public function __construct(
        #[PropertyForMorph]
        #[MapName('node_kind')]
        public string $kind,
    ) {}

    public static function morph(array $properties): ?string
    {
        return $properties['kind'] === 'link' ? LinkData::class : (self::CLASSES[$properties['kind']] ?? FileData::class);
    }
}
