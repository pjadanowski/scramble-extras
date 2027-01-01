<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Spatie\LaravelData\Data;

/**
 * Needs PHP 8.4: only load it in tests that require that version.
 */
class VirtualPropertyData extends Data
{
    public string $full {
        get => $this->first.'!';
    }

    public function __construct(public string $first) {}
}
