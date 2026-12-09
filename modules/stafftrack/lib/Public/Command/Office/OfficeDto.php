<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Dictionary\OfficeGeoRadius;
use Bitrix\StaffTrack\Internals\AbstractDto;
use Bitrix\StaffTrack\Internals\Attribute\Enum;
use Bitrix\StaffTrack\Internals\Attribute\MaxLength;
use Bitrix\StaffTrack\Internals\Attribute\Min;
use Bitrix\StaffTrack\Internals\Attribute\NotEmpty;
use Bitrix\StaffTrack\Internals\Attribute\Nullable;
use Bitrix\StaffTrack\Internals\Attribute\Primary;
use Bitrix\StaffTrack\Internals\Attribute\Range;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;

/**
 * The card of an office as a client sends it. Photos are not a field of the card: they travel beside
 * the DTO as tokens of the uploader.
 *
 * Every InvalidDtoException raised here carries a machine code of the card contract as its message -
 * the domain answers with a code, and the phrase to show is picked by the client.
 *
 * @method self setId(int $id)
 * @method self setTitle(string $title)
 * @method self setLatitude(float $latitude)
 * @method self setLongitude(float $longitude)
 * @method self setGeoRadius(int $geoRadius)
 * @method self setAddress(?string $address)
 * @method self setWorkTimeFrom(?int $workTimeFrom)
 * @method self setWorkTimeTo(?int $workTimeTo)
 * @method self setDescription(?string $description)
 * @method self setOfficeManagerId(?int $officeManagerId)
 * @method self setWorkDays(?array $workDays)
 * @method self setTargetOfficeId(int $targetOfficeId)
 */
final class OfficeDto extends AbstractDto
{
	public const ERROR_INVALID_ID = 'STAFFTRACK_OFFICE_INVALID_ID';
	public const ERROR_INVALID_TITLE = 'STAFFTRACK_OFFICE_INVALID_TITLE';
	public const ERROR_INVALID_COORDS = 'STAFFTRACK_OFFICE_INVALID_COORDS';
	public const ERROR_INVALID_RADIUS = 'STAFFTRACK_OFFICE_INVALID_RADIUS';
	public const ERROR_INVALID_ADDRESS = 'STAFFTRACK_OFFICE_INVALID_ADDRESS';
	public const ERROR_INVALID_WORK_TIME = 'STAFFTRACK_OFFICE_INVALID_WORK_TIME';
	public const ERROR_INVALID_DESCRIPTION = 'STAFFTRACK_OFFICE_INVALID_DESCRIPTION';
	public const ERROR_INVALID_WORK_DAYS = 'STAFFTRACK_OFFICE_INVALID_WORK_DAYS';

	/** Answer of last resort, for a field added to the card without a code of its own. */
	private const ERROR_INVALID_FIELD = 'STAFFTRACK_OFFICE_INVALID_FIELD';

	/**
	 * The spaces cut off the edges of a description: the ones trim() knows and the ones a client trims beside
	 * them - Unicode separators and the byte order mark.
	 */
	private const DESCRIPTION_EDGES_PATTERN = '/^[\s\x{0}\p{Z}\x{FEFF}]+|[\s\x{0}\p{Z}\x{FEFF}]+$/u';

	private const MONDAY = 1;
	private const SUNDAY = 7;
	private const WORK_DAY_TEXT_PATTERN = '/^[1-7]$/D';

	private const ERROR_CODE_BY_PROPERTY = [
		'id' => self::ERROR_INVALID_ID,
		'title' => self::ERROR_INVALID_TITLE,
		'latitude' => self::ERROR_INVALID_COORDS,
		'longitude' => self::ERROR_INVALID_COORDS,
		'geoRadius' => self::ERROR_INVALID_RADIUS,
		'address' => self::ERROR_INVALID_ADDRESS,
		'workTimeFrom' => self::ERROR_INVALID_WORK_TIME,
		'workTimeTo' => self::ERROR_INVALID_WORK_TIME,
		'description' => self::ERROR_INVALID_DESCRIPTION,
		'workDays' => self::ERROR_INVALID_WORK_DAYS,
		'targetOfficeId' => OfficeErrorCode::INVALID_TRANSFER_TARGET,
	];

	#[Primary]
	#[Min(1)]
	public int $id = 0;

	#[NotEmpty]
	#[MaxLength(255)]
	public string $title;

	// No default value on the coordinates on purpose: a property left at its default passes validation
	// untouched, and an office at 0.0 would then be an office with no coordinates at all.
	#[Range(-90, 90)]
	public float $latitude;

	#[Range(-180, 180)]
	public float $longitude;

	#[Enum(OfficeGeoRadius::class)]
	public int $geoRadius;

	#[Nullable]
	#[MaxLength(500)]
	public ?string $address = null;

	/** Minutes from midnight, as the storage keeps them. */
	#[Nullable]
	#[Range(0, 1439)]
	public ?int $workTimeFrom = null;

	#[Nullable]
	#[Range(0, 1439)]
	public ?int $workTimeTo = null;

	/**
	 * Plain text kept as it was typed. Null - the card came without one; the limit is counted in code points
	 * on the text the office would keep, see normalizeDescription().
	 */
	#[Nullable]
	#[MaxLength(1000)]
	public ?string $description = null;

	/**
	 * Zero names nobody. Null is a card sent without the field: a creation writes no office manager, and an
	 * edit keeps the stored one - only an explicit zero takes him off.
	 */
	#[Nullable]
	#[Min(0)]
	public ?int $officeManagerId = null;

	/**
	 * ISO days 1-7 in any order, whole numbers or their text; an empty list or an empty string is no days.
	 * Null is a card sent without the field: an edit keeps the stored days. Mixed, so that a value of
	 * another type reaches validateWorkDays() instead of being dropped by createFromArray().
	 */
	#[Nullable]
	public mixed $workDays = null;

	/**
	 * Not a field of the card: the office the whole staff of a removed one goes to. Zero leaves the staff
	 * without an office, and a creation or an edit passes it at its default.
	 */
	#[Min(0)]
	public int $targetOfficeId = 0;

	/**
	 * @throws InvalidDtoException
	 */
	public function validateAdd(): void
	{
		$this->normalizeDescription();

		if ($this->id > 0)
		{
			throw new InvalidDtoException(self::ERROR_INVALID_ID);
		}

		$this->validateAddProperties();
		$this->validateWorkTimePair();
		$this->validateWorkTimeLength();
		$this->validateWorkDays();
	}

	/**
	 * The card is written whole, so an update is held to the same completeness as a creation.
	 *
	 * @throws InvalidDtoException
	 */
	public function validateUpdate(): void
	{
		$this->normalizeDescription();
		$this->validatePrimary();
		$this->validateAddProperties();
		$this->validateWorkTimePair();
		$this->validateWorkTimeLength();
		$this->validateWorkDays();
	}

	/**
	 * Returns the working days of a validated card: ISO days ascending, or null when the card did not send them.
	 *
	 * @return int[]|null
	 */
	public function getWorkDays(): ?array
	{
		return is_array($this->workDays) ? $this->workDays : null;
	}

	/**
	 * @throws InvalidDtoException
	 */
	public function validateDelete(): void
	{
		$this->validatePrimary();
		$this->validateProperty('targetOfficeId');

		if ($this->targetOfficeId === $this->id)
		{
			throw new InvalidDtoException(OfficeErrorCode::INVALID_TRANSFER_TARGET);
		}
	}

	/**
	 * @throws InvalidDtoException
	 */
	public function validatePrimary(): void
	{
		try
		{
			parent::validatePrimary();
		}
		catch (InvalidDtoException)
		{
			throw new InvalidDtoException(self::ERROR_INVALID_ID);
		}
	}

	/**
	 * A description that is not text is not made into text of its own: the card is taken as one without it.
	 */
	protected function setValue(\ReflectionProperty $property, mixed $value): void
	{
		if ($property->getName() === 'description' && !is_string($value))
		{
			return;
		}

		parent::setValue($property, $value);
	}

	/**
	 * @throws InvalidDtoException
	 */
	protected function validateProperty(string $propertyName): void
	{
		try
		{
			parent::validateProperty($propertyName);
		}
		catch (InvalidDtoException)
		{
			throw new InvalidDtoException(self::ERROR_CODE_BY_PROPERTY[$propertyName] ?? self::ERROR_INVALID_FIELD);
		}
	}

	/**
	 * One form of a line break, and no spaces or line breaks around the text. A description of nothing else
	 * becomes empty.
	 */
	private function normalizeDescription(): void
	{
		if ($this->description === null)
		{
			return;
		}

		$description = str_replace(["\r\n", "\r"], "\n", $this->description);

		// The pattern gives null on text that is not valid UTF-8, and such text keeps the trim() it always had.
		$this->description = preg_replace(self::DESCRIPTION_EDGES_PATTERN, '', $description) ?? trim($description);
	}

	/**
	 * Working hours are a pair: an office either states both ends of its day or states none.
	 *
	 * @throws InvalidDtoException
	 */
	private function validateWorkTimePair(): void
	{
		if (($this->workTimeFrom === null) !== ($this->workTimeTo === null))
		{
			throw new InvalidDtoException(self::ERROR_INVALID_WORK_TIME);
		}
	}

	/**
	 * An end earlier than the start is not an error: the working day then ends on the next day
	 * (a night shift such as 20:00-02:00). Only equal ends are refused - such a day has no length at all.
	 *
	 * @throws InvalidDtoException
	 */
	private function validateWorkTimeLength(): void
	{
		if ($this->workTimeFrom !== null && $this->workTimeFrom === $this->workTimeTo)
		{
			throw new InvalidDtoException(self::ERROR_INVALID_WORK_TIME);
		}
	}

	/**
	 * Leaves the days as ISO days ascending. A type of value the contract does not name is an error here,
	 * not a field left unsent.
	 *
	 * @throws InvalidDtoException
	 */
	private function validateWorkDays(): void
	{
		if ($this->workDays === null)
		{
			return;
		}

		// An empty array does not survive a form-urlencoded request, so a form sends no days as an empty string.
		if ($this->workDays === '')
		{
			$this->workDays = [];

			return;
		}

		if (!is_array($this->workDays) || !array_is_list($this->workDays))
		{
			throw new InvalidDtoException(self::ERROR_INVALID_WORK_DAYS);
		}

		$days = [];
		foreach ($this->workDays as $value)
		{
			$day = $this->parseWorkDay($value);
			if ($day === null || isset($days[$day]))
			{
				throw new InvalidDtoException(self::ERROR_INVALID_WORK_DAYS);
			}

			$days[$day] = $day;
		}

		ksort($days);
		$this->workDays = array_values($days);
	}

	private function parseWorkDay(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= self::MONDAY && $value <= self::SUNDAY ? $value : null;
		}

		if (is_string($value) && preg_match(self::WORK_DAY_TEXT_PATTERN, $value) === 1)
		{
			return (int)$value;
		}

		return null;
	}
}
