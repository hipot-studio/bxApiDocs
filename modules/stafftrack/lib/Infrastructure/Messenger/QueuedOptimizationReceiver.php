<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Messenger;

use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\RecoverableMessageException;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\QueuedOptimizationMessage;
use Bitrix\StaffTrack\Public\Command\Delivery\QueuedRouteOptimization;

final class QueuedOptimizationReceiver extends AbstractReceiver
{
	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof QueuedOptimizationMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		if (!(new QueuedRouteOptimization())->execute($message->optimizationId))
		{
			throw new RecoverableMessageException('Route optimization is busy', retryDelay: 5);
		}
	}
}
