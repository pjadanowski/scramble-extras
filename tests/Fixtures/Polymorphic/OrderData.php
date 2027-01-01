<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use Spatie\LaravelData\Data;

class OrderData extends Data
{
    public function __construct(
        public PaymentData $payment,
        public ?PaymentData $deposit = null,
        /** @var PaymentData[] */
        public array $refunds = [],
    ) {}
}
