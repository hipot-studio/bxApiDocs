<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\CheckInPeriod;

use Bitrix\Main\Type\DateTime;

final class PeriodMarker
{
	public const KIND_MANUAL = 'manual';
	public const KIND_STAY = 'stay';
	public const KIND_MERGED = 'merged';
	public const KINDS = [self::KIND_MANUAL, self::KIND_STAY, self::KIND_MERGED];

	public const SOURCE_MOBILE = 'mobile';
	public const SOURCE_WEB = 'web';

	/**
	 * @param list<string> $sources
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $userId,
		public readonly string $kind,
		public readonly DateTime $time,
		public readonly ?DateTime $endTime,
		public readonly ?int $durationSec,
		public readonly ?int $observedDurationSec,
		public readonly int $utcOffsetSec,
		public readonly string $localDate,
		public readonly array $sources,
		public readonly ?float $latitude,
		public readonly ?float $longitude,
		public readonly ?string $address,
		public readonly bool $addressPending,
		public readonly bool $geoRemoved,
		public readonly int $pointId,
		public readonly int $pointTime,
		public readonly ?string $description = null,
	)
	{
	}

	public function withAddress(?string $address, bool $addressPending): self
	{
		return new self(
			$this->id,
			$this->userId,
			$this->kind,
			$this->time,
			$this->endTime,
			$this->durationSec,
			$this->observedDurationSec,
			$this->utcOffsetSec,
			$this->localDate,
			$this->sources,
			$this->latitude,
			$this->longitude,
			$address,
			$addressPending,
			$this->geoRemoved,
			$this->pointId,
			$this->pointTime,
			$this->description,
		);
	}
}
