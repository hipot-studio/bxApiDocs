<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Counter;

use Bitrix\Booking\Internals\Integration\Pull\PushEvent;
use Bitrix\Booking\Internals\Service\Journal\EventProcessor\PushPull\PushPullCommandType;

class CountersUpdatedPushEventFactory
{
	/**
	 * Only the counter owners saw their numbers change, so they are the recipients. An owner is
	 * not always known, and the event still has to be delivered, so an empty set of real users
	 * falls back to the board tag.
	 *
	 * @param int[] $affectedUserIds
	 */
	public static function create(int $entityId, array $affectedUserIds): PushEvent
	{
		$recipients = array_values(
			array_filter($affectedUserIds, static fn (int $userId): bool => $userId > 0)
		);

		return new PushEvent(
			command: PushPullCommandType::CountersUpdated->value,
			tag: $recipients === [] ? PushPullCommandType::CountersUpdated->getTag() : '',
			recipients: $recipients,
			params: [],
			entityId: $entityId,
		);
	}
}
