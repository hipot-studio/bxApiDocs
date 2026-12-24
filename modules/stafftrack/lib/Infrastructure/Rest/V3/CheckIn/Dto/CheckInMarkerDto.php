<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Dto;

use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarker;

final class CheckInMarkerDto extends Dto
{
	private const LOCAL_TIME_FORMAT = 'H:i:s';

	#[Description('Identifier of the check-in the mark is built from.')]
	public int $id;

	#[Description('Employee the mark belongs to.')]
	public int $userId;

	#[Filterable]
	#[Description(
		'What the mark is: manual is a check-in made by the employee, stay is a stop recorded by the phone,'
		. ' merged is a manual check-in made during a stop.'
	)]
	public CheckInMarkerKind $kind;

	#[Description('Start of the mark in UTC, DATE_ATOM.')]
	public string $time;

	#[Description('Day of the mark in the employee time zone, YYYY-MM-DD.')]
	public string $localDate;

	#[Description('Start of the mark in the employee time zone, HH:MM:SS.')]
	public string $localTime;

	#[Description('End of a stay in UTC, DATE_ATOM. Null for a manual check-in.')]
	public ?string $endTime;

	#[Description(
		'Length of a stay in seconds. A stay still open is closed by the end of the work day, otherwise by the end'
		. ' of the local day or by now. Null for a manual check-in.'
	)]
	public ?int $durationSec;

	#[Description('Part of the stay confirmed by recorded points, in seconds. Null for a manual check-in.')]
	public ?int $observedDurationSec;

	#[ElementType('string')]
	#[Description('Where the check-ins of the mark came from: mobile, web.')]
	public array $sources;

	#[Description('Text the employee wrote with a manual check-in. Null for a stay and for an empty text.')]
	public ?string $description;

	#[Description('Latitude of the mark. Null when the location was removed or not recorded.')]
	public ?float $latitude;

	#[Description('Longitude of the mark. Null when the location was removed or not recorded.')]
	public ?float $longitude;

	#[Description('Address of the mark. Null while it is resolved or when it is unknown.')]
	public ?string $address;

	#[Description('The address is being resolved in the background: request the mark again later.')]
	public bool $addressPending;

	#[Description('The location of the mark was removed by the retention policy.')]
	public bool $geoRemoved;

	public static function fromMarker(PeriodMarker $marker): self
	{
		$dto = new self();
		$timestamp = $marker->time->getTimestamp();
		$dto->id = $marker->id;
		$dto->userId = $marker->userId;
		$dto->kind = CheckInMarkerKind::from($marker->kind);
		$dto->time = self::toUtc($marker->time);
		$dto->localDate = $marker->localDate;
		$dto->localTime = gmdate(self::LOCAL_TIME_FORMAT, $timestamp + $marker->utcOffsetSec);
		$dto->endTime = $marker->endTime === null ? null : self::toUtc($marker->endTime);
		$dto->durationSec = $marker->durationSec;
		$dto->observedDurationSec = $marker->observedDurationSec;
		$dto->sources = $marker->sources;
		$dto->description = $marker->description;
		$dto->latitude = $marker->latitude;
		$dto->longitude = $marker->longitude;
		$dto->address = $marker->address;
		$dto->addressPending = $marker->addressPending;
		$dto->geoRemoved = $marker->geoRemoved;

		return $dto;
	}

	private static function toUtc(DateTime $time): string
	{
		return (new \DateTimeImmutable('@' . $time->getTimestamp()))->format(DATE_ATOM);
	}
}
