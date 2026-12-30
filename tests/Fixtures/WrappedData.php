<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Spatie\LaravelData\Data;

class WrappedData extends Data
{
    public function __construct(public string $name) {}

    public function defaultWrap(): string
    {
        return 'item';
    }
}
