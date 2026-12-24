<?php

namespace Bitrix\StaffTrack\Public\Command;

use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internals\AbstractDto;
use Bitrix\StaffTrack\Internals\Attribute\Enum;
use Bitrix\StaffTrack\Internals\Attribute\MaxLength;
use Bitrix\StaffTrack\Internals\Attribute\Min;
use Bitrix\StaffTrack\Internals\Attribute\NotEmpty;
use Bitrix\StaffTrack\Internals\Attribute\Nullable;
use Bitrix\StaffTrack\Internals\Attribute\Primary;
use Bitrix\StaffTrack\Internals\Attribute\Range;
use Bitrix\StaffTrack\Internals\Attribute\Skip;

/**
 * @method self setId(int $id)
 * @method self setUserId(int $userId)
 * @method self setDateCreate(?DateTime $dateCreate)
 * @method self setEntityType(int $entityType)
 * @method self setDescription(?string $description)
 * @method self setMessageIds(array $messageIds)
 * @method self setLatitude(float $latitude)
 * @method self setLongitude(float $longitude)
 * @method self setUserTimezone(?int $userTimezone)
 * @method self setAddress(?string $address)
 * @method self setFileIds(array $fileIds)
 * @method self setSkipWorkDayStart(bool $skipWorkDayStart)
 * @method self setSkipDialogSelectionSave(bool $skipDialogSelectionSave)
 * @method self setSource(int $source)
 * @method self setDivergent(bool $divergent)
 * @method self setOfficeId(?int $officeId)
 */
final class CheckInDto extends AbstractDto
{
	protected function setValue(\ReflectionProperty $property, mixed $value): void
	{
		if (in_array($property->getName(), ['source', 'divergent', 'officeId'], true))
		{
			return;
		}

		if ($property->getName() === 'dateCreate' && is_numeric($value) && $value > 0)
		{
			$property->setValue($this, DateTime::createFromTimestamp((int)$value));

			return;
		}

		if (
			in_array($property->getName(), ['skipWorkDayStart', 'skipDialogSelectionSave'], true)
			&& !is_bool($value)
		)
		{
			$property->setValue($this, filter_var($value, FILTER_VALIDATE_BOOLEAN));

			return;
		}

		parent::setValue($property, $value);
	}

	#[Primary]
	#[Min(1)]
	public int $id = 0;

	#[NotEmpty]
	#[Min(1)]
	public int $userId;

	#[Nullable]
	public ?DateTime $dateCreate = null;

	#[Enum(CheckInType::class)]
	public int $entityType;

	#[Nullable]
	#[MaxLength(255)]
	public ?string $description = null;

	public array $messageIds = [];

	#[Nullable]
	#[MaxLength(255)]
	public ?string $address = null;

	#[NotEmpty]
	#[Range(-90, 90)]
	public float $latitude = 0.0;

	#[NotEmpty]
	#[Range(-180, 180)]
	public float $longitude = 0.0;

	#[Nullable]
	public ?int $userTimezone = null;

	#[Nullable]
	public ?array $dialogIds = null;

	public array $fileIds = [];

	#[Nullable]
	public ?string $snapshotUrl = null;

	#[Nullable]
	public ?string $locationExternalId = null;

	#[Nullable]
	public ?string $locationSourceCode = null;

	public bool $skipWorkDayStart = false;

	public bool $skipDialogSelectionSave = false;

	#[Skip]
	#[Enum(CheckInSource::class)]
	public int $source = CheckInSource::MOBILE->value;

	#[Skip]
	public bool $divergent = false;

	#[Skip]
	#[Nullable]
	public ?int $officeId = null;
}
