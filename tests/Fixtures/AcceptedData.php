<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Illuminate\Http\Request;
use Spatie\LaravelData\Data;

class AcceptedData extends Data
{
    public function __construct(public string $name) {}

    protected function calculateResponseStatus(Request $request): int
    {
        return 202;
    }
}
