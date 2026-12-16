<?php declare(strict_types=1);

namespace Emz\Monitorio\Price\ScheduledTask;

use Emz\Monitorio\Price\Message\PricePushFlushMessage;
use Emz\Monitorio\Price\PricePushConfig;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `handles` explizit: der __invoke(ScheduledTask)-Typehint der Basisklasse
 * wuerde sonst auf alle ScheduledTask-Messages matchen.
 */
#[AsMessageHandler(handles: PricePushFlushTask::class)]
final class PricePushFlushTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly MessageBusInterface $messageBus,
        private readonly PricePushConfig $config,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        if (!$this->config->isActive()) {
            return;
        }

        $this->messageBus->dispatch(new PricePushFlushMessage(), $this->config->transportStamps());
    }
}
