<?php

namespace App\Message;

class RecalculateReservationsMessage
{
    public function __construct(
        public readonly int $cancelledOrderId,
    ) {}
}
