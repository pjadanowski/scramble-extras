<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic;

use Spatie\LaravelData\DataCollection;

class PolymorphicController
{
    public function pay(PaymentData $payment): PaymentData
    {
        return $payment;
    }

    public function search(PaymentData $payment)
    {
        return response()->json($payment);
    }

    public function order(OrderData $order): OrderData
    {
        return $order;
    }

    public function node(NodeData $node): NodeData
    {
        return $node;
    }

    public function amount(PaymentData $payment)
    {
        return $payment->only('amount');
    }

    public function upload(MediaData $media): void {}

    public function media(RemoteData $media): MediaData
    {
        return MediaData::from($media);
    }

    public function payments()
    {
        return PaymentData::collect([], DataCollection::class);
    }
}
