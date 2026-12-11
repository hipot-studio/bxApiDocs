<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

/**
 * What a to-do carries beside the fields of an activity, as a reader is given it: the values the editor of a
 * to-do keeps in the settings, the ping offsets, the columns of the calendar and what the event says of itself.
 *
 * @internal
 */
final readonly class TodoSection
{
	/**
	 * @param int[] $pingOffsets minutes before the deadline, in the order they are stored.
	 * @param array{entityTypeId: int, entityId: int}[] $clients the contacts and the companies the reader may read.
	 * @param TodoCalendar|null $calendar null for a to-do without an event of the calendar.
	 */
	public function __construct(
		public ?string $colorId,
		public array $pingOffsets,
		public array $clients,
		public ?string $address,
		public ?string $link,
		public ?int $calendarEventId,
		public bool $isOverlappingEvent,
		public ?TodoCalendar $calendar,
	)
	{
	}
}
