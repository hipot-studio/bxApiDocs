<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Entity\Activity\ProviderPayload;
use Bitrix\Crm\V2\Internal\Entity\Activity\StorageFieldTransit;

/**
 * The input of the activity pipeline a write of a to-do is assembled into.
 *
 * @internal
 */
final class TodoWriteInput
{
	/**
	 * @param array<string, mixed> $calendarInput the calendar input of an operation context, legacy keys.
	 */
	public function __construct(
		public readonly Activity $activity,
		public readonly ProviderPayload $payload,
		public readonly StorageFieldTransit $transit,
		public readonly array $calendarInput,
		public readonly bool $skipCurrentCalendarEvent,
	)
	{
	}
}
