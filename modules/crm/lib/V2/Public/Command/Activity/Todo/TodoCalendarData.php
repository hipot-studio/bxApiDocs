<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity\Todo;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;

/**
 * What a write of a to-do says about its calendar event. Immutable: every with*() answers a copy with the field
 * given, and {@see self::has()} tells a field the caller named from one he left alone.
 */
final class TodoCalendarData
{
	public const SECTION_ID = 'sectionId';
	public const START_TIME = 'startTime';
	public const END_TIME = 'endTime';
	public const ATTENDEES_ID = 'attendeesId';
	public const LOCATION_ID = 'locationId';

	private const FIELDS = [
		self::SECTION_ID,
		self::START_TIME,
		self::END_TIME,
		self::ATTENDEES_ID,
		self::LOCATION_ID,
	];

	/** @var array<string, true> */
	private array $given = [];

	private ?int $sectionId = null;
	private ?DateTime $startTime = null;
	private ?DateTime $endTime = null;

	/** @var int[]|null */
	private ?array $attendeesId = null;

	private ?string $locationId = null;

	/**
	 * @throws ArgumentException on a name that is no field of the section.
	 */
	public function has(string $field): bool
	{
		if (!in_array($field, self::FIELDS, true))
		{
			throw new ArgumentException("'{$field}' is not a field of the calendar of a to-do");
		}

		return isset($this->given[$field]);
	}

	public function getSectionId(): ?int
	{
		return $this->sectionId;
	}

	public function getStartTime(): ?DateTime
	{
		return $this->startTime;
	}

	public function getEndTime(): ?DateTime
	{
		return $this->endTime;
	}

	/**
	 * @return int[]|null
	 */
	public function getAttendeesId(): ?array
	{
		return $this->attendeesId;
	}

	public function getLocationId(): ?string
	{
		return $this->locationId;
	}

	public function withSectionId(int $sectionId): self
	{
		return $this->with(self::SECTION_ID, $sectionId);
	}

	public function withStartTime(DateTime $startTime): self
	{
		return $this->with(self::START_TIME, clone $startTime);
	}

	public function withEndTime(DateTime $endTime): self
	{
		return $this->with(self::END_TIME, clone $endTime);
	}

	/**
	 * @param int[] $attendeesId
	 */
	public function withAttendeesId(array $attendeesId): self
	{
		return $this->with(self::ATTENDEES_ID, array_values(array_map('intval', $attendeesId)));
	}

	public function withLocationId(string $locationId): self
	{
		return $this->with(self::LOCATION_ID, $locationId);
	}

	private function with(string $field, mixed $value): self
	{
		$copy = clone $this;
		$copy->{$field} = $value;
		$copy->given[$field] = true;

		return $copy;
	}
}
