<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\Message;

use Emz\Monitorio\Price\PricePushService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PricePushFlushHandler
{
    public function __construct(private readonly PricePushService $pricePushService)
    {
    }

    public function __invoke(PricePushFlushMessage $message): void
    {
        $this->pricePushService->runMaintenance();
    }
}
