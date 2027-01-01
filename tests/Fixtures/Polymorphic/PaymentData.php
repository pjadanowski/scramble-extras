<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use Spatie\LaravelData\Attributes\PropertyForMorph;
use Spatie\LaravelData\Contracts\PropertyMorphableData;
use Spatie\LaravelData\Data;

abstract class PaymentData extends Data implements PropertyMorphableData
{
    public function __construct(
        #[PropertyForMorph]
        public PaymentType $type,
    ) {}

    public static function morph(array $properties): ?string
    {
        return match ($properties['type']) {
            PaymentType::Card => CardPaymentData::class,
            PaymentType::Transfer => TransferPaymentData::class,
            default => null,
        };
    }
}
