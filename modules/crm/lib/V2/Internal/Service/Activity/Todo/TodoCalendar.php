<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

use Bitrix\Main\Type\DateTime;

/**
 * The event of the calendar of a to-do, as {@see TodoSection} carries it.
 *
 * @internal
 */
final readonly class TodoCalendar
{
	/**
	 * @param int[] $attendeesId
	 * @param string|null $locationId the meeting room in the encoding of the calendar.
	 * @param int|null $hostId the host the event names; null where the calendar is not installed or the event
	 *        is gone.
	 */
	public function __construct(
		public ?int $sectionId,
		public ?DateTime $startTime,
		public ?DateTime $endTime,
		public array $attendeesId,
		public ?string $locationId,
		public ?int $hostId,
	)
	{
	}
}
