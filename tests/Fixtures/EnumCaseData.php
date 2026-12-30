<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures;

use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;

class EnumCaseData extends Data
{
    #[In(StatusEnum::Active)]
    public string $status;
}
