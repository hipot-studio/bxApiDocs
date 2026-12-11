<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\ElementsType;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Validation\Rule\Enum\Type;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The calendar event of a to-do, {@see TodoActivityDto::$calendar}.
 *
 * Without a section no event is created. The start of the event is the deadline of the to-do: a `startTime`
 * other than `deadlineTime` is refused. The organizer of the event, `hostId`, is read only, and it is null
 * on a portal without the Calendar module.
 */
final class TodoCalendarDto extends Dto
{
	#[Editable]
	public ?int $sectionId;

	#[Editable]
	public ?DateTime $startTime;

	#[Editable]
	public ?DateTime $endTime;

	/** The employees invited to the event; a non-empty list makes the event a meeting. */
	#[Editable]
	#[ElementType('int')]
	#[ElementsType(Type::Integer)]
	public array $attendeesId;

	/** The meeting room in the encoding of the Calendar module; it excludes {@see TodoActivityDto::$address}. */
	#[Editable]
	public ?string $locationId;

	public ?int $hostId;
}
