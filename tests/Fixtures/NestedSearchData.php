<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Spatie\LaravelData\Data;

class NestedSearchData extends Data
{
    public function __construct(
        /** @var array<int, string> */
        public array $tags,
        public PlainData $owner,
        public ?PlainData $reviewer,
    ) {}
}
