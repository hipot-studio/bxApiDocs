<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity\Todo;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;

/**
 * What a write of a to-do says: the fields of the activity and the section of the to-do.
 *
 * IMMUTABLE, BUILT FIELD BY FIELD. Every with*() answers a copy with the field given. A field nobody gave is left
 * alone by the write, and {@see self::has()} is how the write tells one from the other: a getter answers null for
 * both. An empty list given on purpose - bindings, clients, ping offsets, attendees - is a value and clears what
 * was stored.
 *
 * A pair of an object is `[entityTypeId, entityId]`, both integers.
 */
final class TodoActivityData
{
	public const OWNER_ID = 'ownerId';
	public const SUBJECT = 'subject';
	public const DESCRIPTION = 'description';
	public const DEADLINE_TIME = 'deadlineTime';
	public const ASSIGNED_BY_ID = 'assignedById';
	public const IS_IMPORTANT = 'isImportant';
	public const BINDINGS = 'bindings';
	public const COLOR_ID = 'colorId';
	public const PING_OFFSETS = 'pingOffsets';
	public const CLIENTS = 'clients';
	public const ADDRESS = 'address';
	public const LINK = 'link';
	public const CALENDAR = 'calendar';
	public const FILES = 'files';

	private const FIELDS = [
		self::OWNER_ID,
		self::SUBJECT,
		self::DESCRIPTION,
		self::DEADLINE_TIME,
		self::ASSIGNED_BY_ID,
		self::IS_IMPORTANT,
		self::BINDINGS,
		self::COLOR_ID,
		self::PING_OFFSETS,
		self::CLIENTS,
		self::ADDRESS,
		self::LINK,
		self::CALENDAR,
		self::FILES,
	];

	/** @var array<string, true> */
	private array $given = [];

	private ?int $ownerId = null;
	private ?string $subject = null;
	private ?string $description = null;
	private ?DateTime $deadlineTime = null;
	private ?int $assignedById = null;
	private ?bool $isImportant = null;

	/** @var array<array{0: int, 1: int}>|null */
	private ?array $bindings = null;

	private ?string $colorId = null;

	/** @var int[]|null */
	private ?array $pingOffsets = null;

	/** @var array<array{0: int, 1: int}>|null */
	private ?array $clients = null;

	private ?string $address = null;
	private ?string $link = null;
	private ?TodoCalendarData $calendar = null;
	private ?TodoFilesData $files = null;

	/**
	 * Whether the write names the field.
	 *
	 * @throws ArgumentException on a name that is no field of a to-do.
	 */
	public function has(string $field): bool
	{
		if (!in_array($field, self::FIELDS, true))
		{
			throw new ArgumentException("'{$field}' is not a field of a to-do");
		}

		return isset($this->given[$field]);
	}

	public function getOwnerId(): ?int
	{
		return $this->ownerId;
	}

	public function getSubject(): ?string
	{
		return $this->subject;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function getDeadlineTime(): ?DateTime
	{
		return $this->deadlineTime;
	}

	public function getAssignedById(): ?int
	{
		return $this->assignedById;
	}

	public function isImportant(): ?bool
	{
		return $this->isImportant;
	}

	/**
	 * @return array<array{0: int, 1: int}>|null
	 */
	public function getBindings(): ?array
	{
		return $this->bindings;
	}

	public function getColorId(): ?string
	{
		return $this->colorId;
	}

	/**
	 * @return int[]|null
	 */
	public function getPingOffsets(): ?array
	{
		return $this->pingOffsets;
	}

	/**
	 * @return array<array{0: int, 1: int}>|null
	 */
	public function getClients(): ?array
	{
		return $this->clients;
	}

	public function getAddress(): ?string
	{
		return $this->address;
	}

	public function getLink(): ?string
	{
		return $this->link;
	}

	public function getCalendar(): ?TodoCalendarData
	{
		return $this->calendar;
	}

	public function getFiles(): ?TodoFilesData
	{
		return $this->files;
	}

	public function withOwnerId(int $ownerId): self
	{
		return $this->with(self::OWNER_ID, $ownerId);
	}

	public function withSubject(string $subject): self
	{
		return $this->with(self::SUBJECT, $subject);
	}

	public function withDescription(string $description): self
	{
		return $this->with(self::DESCRIPTION, $description);
	}

	public function withDeadlineTime(DateTime $deadlineTime): self
	{
		return $this->with(self::DEADLINE_TIME, clone $deadlineTime);
	}

	public function withAssignedById(int $assignedById): self
	{
		return $this->with(self::ASSIGNED_BY_ID, $assignedById);
	}

	public function withImportant(bool $isImportant): self
	{
		return $this->with(self::IS_IMPORTANT, $isImportant);
	}

	/**
	 * @param array<array{0: int, 1: int}> $bindings
	 */
	public function withBindings(array $bindings): self
	{
		return $this->with(self::BINDINGS, self::pairsOf($bindings));
	}

	public function withColorId(string $colorId): self
	{
		return $this->with(self::COLOR_ID, $colorId);
	}

	/**
	 * @param int[] $pingOffsets offsets before the deadline, in minutes.
	 */
	public function withPingOffsets(array $pingOffsets): self
	{
		return $this->with(self::PING_OFFSETS, array_values(array_map('intval', $pingOffsets)));
	}

	/**
	 * @param array<array{0: int, 1: int}> $clients
	 */
	public function withClients(array $clients): self
	{
		return $this->with(self::CLIENTS, self::pairsOf($clients));
	}

	public function withAddress(string $address): self
	{
		return $this->with(self::ADDRESS, $address);
	}

	public function withLink(string $link): self
	{
		return $this->with(self::LINK, $link);
	}

	public function withCalendar(TodoCalendarData $calendar): self
	{
		return $this->with(self::CALENDAR, $calendar);
	}

	public function withFiles(TodoFilesData $files): self
	{
		return $this->with(self::FILES, $files);
	}

	private function with(string $field, mixed $value): self
	{
		$copy = clone $this;
		$copy->{$field} = $value;
		$copy->given[$field] = true;

		return $copy;
	}

	/**
	 * @param array<mixed> $pairs
	 * @return array<array{0: int, 1: int}>
	 * @throws ArgumentException on an element that is no pair.
	 */
	private static function pairsOf(array $pairs): array
	{
		$result = [];
		foreach ($pairs as $pair)
		{
			if (!is_array($pair) || count($pair) !== 2)
			{
				throw new ArgumentException('An object is named by the pair [entityTypeId, entityId]');
			}

			[$entityTypeId, $entityId] = array_values($pair);
			$result[] = [(int)$entityTypeId, (int)$entityId];
		}

		return $result;
	}
}
