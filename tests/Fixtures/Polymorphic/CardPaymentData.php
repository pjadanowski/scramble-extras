<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

class CardPaymentData extends PaymentData
{
    public function __construct(
        public string $number,
        public int $amount,
    ) {
        parent::__construct(PaymentType::Card);
    }
}
