<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\Common\ItemIdentifierDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\User\EmployeeDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure\FilterableByNull;
use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\ElementsType;
use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\PositiveNumber;
use Bitrix\Crm\V2\Internal\Entity\Activity\Enum\DescriptionType;
use Bitrix\Crm\V2\Internal\Entity\Activity\Enum\Direction;
use Bitrix\Crm\V2\Internal\Entity\Activity\Enum\Type;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Validation\Rule\Enum\Type as ValueType;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\RelationToOne;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Realisation\Dto\FileDto;

/**
 * The external contract of a to-do, `crm.<entity>.activity.todo.*`: every field of {@see ActivityDto}, read the same
 * way, and the section of the to-do next to them, flat.
 *
 * The fields of the base contract are repeated here rather than inherited, and a test compares the two lists. The
 * elements of `bindings` are the identifiers of a write, {@see ItemIdentifierDto}: the same pair the base answers.
 *
 * Writing: `null` and a missing field leave the field as it is, `[]` clears a list. `ownerId` is the object of the
 * type of the route the new to-do is created in; it is required by `add` and never answered. On `update` it only
 * names the object whose storage keeps the uploaded files. `files` replaces the whole set: an element is either a
 * new upload or `{id}` of a file the to-do already has.
 *
 * Read only: `calendarEventId`, `isOverlappingEvent` and `calendar.hostId`, besides the base fields without
 * {@see Editable}.
 */
final class TodoActivityDto extends Dto implements FilterableByNull
{
	#[Filterable]
	#[Sortable]
	public int $id;

	#[Filterable]
	public Type $type;

	#[Filterable]
	public ?string $providerId;

	#[Filterable]
	public ?string $providerTypeId;

	#[Editable]
	public string $subject;

	#[Editable]
	public ?string $description;

	public ?DescriptionType $descriptionType;

	#[Filterable]
	public bool $isCompleted;

	#[Editable]
	#[Filterable]
	public ?int $assignedById;

	#[RelationToOne('assignedById', 'id')]
	public ?EmployeeDto $assignedBy;

	public ?int $authorId;

	#[RelationToOne('authorId', 'id')]
	public ?EmployeeDto $author;

	public ?int $editorId;

	#[RelationToOne('editorId', 'id')]
	public ?EmployeeDto $editor;

	public ?string $originatorId;

	public ?string $originId;

	#[Editable]
	public bool $isImportant;

	#[Filterable]
	public Direction $direction;

	public bool $isIncomingChannel;

	#[Filterable]
	#[Sortable]
	public DateTime $createdTime;

	#[Filterable]
	#[Sortable]
	public DateTime $updatedTime;

	#[Filterable]
	#[Sortable]
	public ?DateTime $startTime;

	#[Sortable]
	public ?DateTime $endTime;

	/** The moment the to-do is due; the start of the calendar event, if there is one. */
	#[Editable]
	#[Required(['add'])]
	#[Filterable]
	#[Sortable]
	public ?DateTime $deadlineTime;

	/**
	 * Every CRM object the to-do is bound to. A write replaces the set; it has to keep an object of the type of
	 * the route.
	 *
	 * @var DtoCollection<ItemIdentifierDto>
	 */
	#[Editable]
	#[ElementType(ItemIdentifierDto::class)]
	public DtoCollection $bindings;

	/** @var DtoCollection<ActivityCommunicationDto> */
	#[ElementType(ActivityCommunicationDto::class)]
	public DtoCollection $communications;

	/**
	 * The documents of the to-do. An upload is stored by the server in the hidden storage of the Disk; an element
	 * kept by `{id}` names a file of this to-do.
	 *
	 * @var DtoCollection<FileDto>
	 */
	#[Editable]
	#[ElementType(FileDto::class)]
	public DtoCollection $files;

	/** The CRM object of the type of the route a new to-do is created in. Not answered. */
	#[Editable]
	#[Required(['add'])]
	#[PositiveNumber]
	public int $ownerId;

	/** The color of the card: `default` or one of the colors the portal configures. */
	#[Editable]
	public ?string $colorId;

	/** Reminders, in minutes before the deadline; the repeated ones are dropped. */
	#[Editable]
	#[ElementType('int')]
	#[ElementsType(ValueType::Integer)]
	public array $pingOffsets;

	/**
	 * The contacts and the companies of the to-do. Reading drops the ones the user may not read.
	 *
	 * @var DtoCollection<ItemIdentifierDto>
	 */
	#[Editable]
	#[ElementType(ItemIdentifierDto::class)]
	public DtoCollection $clients;

	/** A free address; it excludes a meeting room of the calendar. */
	#[Editable]
	public ?string $address;

	#[Editable]
	public ?string $link;

	#[Editable]
	public ?TodoCalendarDto $calendar;

	public ?int $calendarEventId;

	/** Whether an attendee of the calendar event is busy at its time. */
	public bool $isOverlappingEvent;

	/**
	 * A collection of the contract is answered as a JSON array, and an empty one as `[]`, as by
	 * {@see ActivityDto::toArray()}.
	 */
	public function toArray(bool $rawData = false): array
	{
		$values = parent::toArray($rawData);

		foreach ($values as $name => $value)
		{
			if ($value instanceof DtoCollection)
			{
				$values[$name] = $value->toArray();
			}
		}

		return $values;
	}
}
