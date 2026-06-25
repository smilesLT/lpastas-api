<?php

namespace App\MessageHandler;

use App\Message\RecalculateReservationsMessage;
use App\Service\RecalculationService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class RecalculateReservationsHandler
{
    public function __construct(
        private readonly RecalculationService $recalculationService,
    ) {}

    public function __invoke(RecalculateReservationsMessage $message): void
    {
        $this->recalculationService->recalculate($message->cancelledOrderId);
    }
}
