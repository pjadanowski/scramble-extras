<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

class TransferPaymentData extends PaymentData
{
    public function __construct(
        public string $iban,
        public int $amount,
        public ?string $title = null,
    ) {
        parent::__construct(PaymentType::Transfer);
    }
}
