<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\Message;

use Emz\Monitorio\Price\PricePushConfig;
use Emz\Monitorio\Price\PricePushService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PriceChangedHandler
{
    public function __construct(
        private readonly PricePushConfig $config,
        private readonly PricePushService $pricePushService,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(PriceChangedMessage $message): void
    {
        if (!$this->config->isActive()) {
            return;
        }

        // Scheitert das Ablegen, wiederholt der Messenger die Message.
        $this->pricePushService->enqueueChanges(
            $message->productIds,
            $message->occurredAt,
            $message->writerKind,
            $message->integrationId
        );

        // Ab hier liegen die Events in der Outbox. Ein Fehler beim Senden darf
        // die Message nicht wiederholen lassen, sonst kaemen dieselben
        // Aenderungen ein zweites Mal unter neuen eventIds in die Outbox.
        try {
            $this->pricePushService->flushOutbox();
        } catch (\Throwable $e) {
            $this->logger->warning('Monitorio price push: sending failed, the outbox keeps the batches: ' . $e->getMessage());
        }
    }
}
