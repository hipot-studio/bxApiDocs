<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Messenger\Receiver;

use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\NewApps\AvailabilityProjector;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\CatalogAvailabilityMessage;

final class CatalogAvailabilityReceiver extends AbstractReceiver
{
	public function __construct(
		private readonly AvailabilityProjector $projector = new AvailabilityProjector(),
	) {}

	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof CatalogAvailabilityMessage)
		{
			throw new UnprocessableMessageException($message);
		}
		$nextAfterId = null;
		if ($message->catalogItemId > 0)
		{
			$nextAfterId = $this->projector->projectItemPage(
				$message->catalogItemId, $message->afterId, $message->maxId,
			);
		}
		elseif ($message->userId > 0)
		{
			$nextAfterId = $this->projector->projectUserPage($message->userId, $message->afterId, $message->maxId);
		}
		if ($nextAfterId !== null)
		{
			$next = clone $message;
			$next->afterId = $nextAfterId;
			$next->send(CatalogAvailabilityMessage::QUEUE);
		}
	}
}
