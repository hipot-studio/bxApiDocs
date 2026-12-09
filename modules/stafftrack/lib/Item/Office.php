<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\StaffTrack\Dictionary\OfficeManagerRelease;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Item\Collection\OfficeEmployeeCollection;
use Bitrix\StaffTrack\Item\Collection\OfficePhotoCollection;

class Office implements Arrayable
{
	/**
	 * @param ?string $accessRequestStatus Where the viewer's request to see the staff stands -
	 *     'none', 'pending' or 'rejected' - on a card whose staff is closed to them; null otherwise.
	 * @param bool $canManageAccess Whether the viewer may manage who sees the staff of the office.
	 * @param ?int $pendingAccessRequestCount How many requests to see the staff wait for a decision, for a
	 *     viewer who may manage the access; null for anyone else.
	 * @param int[] $workingDays ISO days of the week the office works on, ascending; empty when none are set.
	 */
	public function __construct(
		public int $id,
		public string $title,
		public OfficeAddress $address,
		public int $geoZoneRadius,
		public OfficePhotoCollection $photos,
		public int $assignedCount,
		public bool $isEmployeeListAvailable,
		public OfficeEmployeeCollection $employees,
		public bool $canEdit,
		public ?OfficeWorkingHours $workingHours = null,
		public string $version = '',
		public bool $canDelete = false,
		public bool $carriesOfficeManager = false,
		public ?OfficeManager $officeManager = null,
		public ?OfficeManagerRelease $officeManagerRelease = null,
		public ?string $accessRequestStatus = null,
		public ?string $description = null,
		public OfficeStaffVisibility $staffVisibility = OfficeStaffVisibility::ALL,
		public bool $canManageAccess = false,
		public ?int $pendingAccessRequestCount = null,
		public ?OfficeEmployeeTabs $employeeTabs = null,
		public bool $carriesEmployeeTabs = false,
		public array $workingDays = [],
	) {}

	public function toArray(): array
	{
		$office = [
			'id' => $this->id,
			'title' => $this->title,
			'address' => $this->address->toArray(),
			'geoZoneRadius' => $this->geoZoneRadius,
			'workingHours' => $this->workingHours?->toArray(),
			'workingDays' => $this->workingDays,
		];

		if ($this->description !== null)
		{
			$office['description'] = $this->description;
		}

		return $office + [
			...$this->officeManagerToArray(),
			'photos' => $this->photos->toArray(),
			'assignedCount' => $this->assignedCount,
			'isEmployeeListAvailable' => $this->isEmployeeListAvailable,
			'employees' => $this->employees->toArray(),
			...$this->employeeTabsToArray(),
			'canEdit' => $this->canEdit,
			'canDelete' => $this->canDelete,
			'version' => $this->version,
			'accessRequestStatus' => $this->accessRequestStatus,
			'staffVisibility' => $this->staffVisibility->value,
			'canManageAccess' => $this->canManageAccess,
			'pendingAccessRequestCount' => $this->pendingAccessRequestCount,
		];
	}

	/**
	 * Only the card carries the office manager: the directory keeps the shape it was released with.
	 */
	private function officeManagerToArray(): array
	{
		if (!$this->carriesOfficeManager)
		{
			return [];
		}

		$fields = ['officeManager' => $this->officeManager?->toArray()];
		if ($this->officeManagerRelease !== null)
		{
			$fields['officeManagerRelease'] = $this->officeManagerRelease->value;
		}

		return $fields;
	}

	private function employeeTabsToArray(): array
	{
		if (!$this->carriesEmployeeTabs)
		{
			return [];
		}

		return ['employeeTabs' => $this->employeeTabs?->toArray()];
	}
}
