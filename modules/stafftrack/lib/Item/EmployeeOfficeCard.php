<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\StaffTrack\Dictionary\EmployeeOfficeCardStatus;
use Bitrix\StaffTrack\Dictionary\OfficePresence;
use Bitrix\StaffTrack\Internal\Service\Office\OfficesTariffRule;

final class EmployeeOfficeCard implements Arrayable
{
	public function __construct(
		public EmployeeOfficeCardStatus $status,
		public ?int $officeId = null,
		public ?string $title = null,
		public ?string $snapshotUrl = null,
		public ?string $address = null,
		public ?OfficePresence $presence = null,
		public ?OfficeWorkingHours $workingHours = null,
		public bool $canAssign = false,
		public bool $canUnassign = false,
	) {}

	public static function available(
		int $officeId,
		string $title,
		?string $snapshotUrl,
		?string $address = null,
		?OfficePresence $presence = null,
		?OfficeWorkingHours $workingHours = null,
	): self
	{
		return new self(
			EmployeeOfficeCardStatus::AVAILABLE,
			$officeId,
			$title,
			$snapshotUrl,
			$address,
			$presence,
			$workingHours,
		);
	}

	public static function noOffice(): self
	{
		return new self(EmployeeOfficeCardStatus::NO_OFFICE);
	}

	public static function unavailable(): self
	{
		return new self(EmployeeOfficeCardStatus::UNAVAILABLE);
	}

	public static function tariffLocked(): self
	{
		return new self(EmployeeOfficeCardStatus::TARIFF_LOCKED);
	}

	public function withCanAssign(bool $canAssign): self
	{
		$card = clone $this;
		$card->canAssign = $canAssign;

		return $card;
	}

	public function withCanUnassign(bool $canUnassign): self
	{
		$card = clone $this;
		$card->canUnassign = $canUnassign;

		return $card;
	}

	public function toArray(): array
	{
		return [
			'status' => $this->status->value,
			'officeId' => $this->officeId,
			'title' => $this->title,
			'snapshotUrl' => $this->snapshotUrl,
			'address' => $this->address,
			'presence' => $this->presence?->value,
			'workingHours' => $this->workingHours?->toArray(),
			'featureId' => $this->status === EmployeeOfficeCardStatus::TARIFF_LOCKED
				? OfficesTariffRule::CLOUD_FEATURE_ID
				: null
			,
			'canAssign' => $this->canAssign,
			'canUnassign' => $this->canUnassign,
		];
	}
}
