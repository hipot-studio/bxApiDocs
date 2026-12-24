<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Item;

/**
 * The tabs of an office and the identifiers of the first page of the first tab, before the employees
 * of that page are built: a caller may build them together with other pages in one pass.
 */
final class EmployeeTabsLayout
{
	/**
	 * @param Item\OfficeEmployeeTab[] $items
	 * @param int[] $firstPageUserIds
	 */
	public function __construct(
		public readonly array $items,
		public readonly int $firstDepartmentId,
		public readonly array $firstPageUserIds,
		public readonly int $nextAfterUserId,
		public readonly bool $hasMore,
	) {}

	public function toTabs(Item\Collection\OfficeEmployeeCollection $employees): Item\OfficeEmployeeTabs
	{
		return new Item\OfficeEmployeeTabs(
			items: $this->items,
			firstPage: new Item\OfficeEmployeeTabPage(
				departmentId: $this->firstDepartmentId,
				employees: $employees,
				nextAfterUserId: $this->nextAfterUserId,
				hasMore: $this->hasMore,
			),
		);
	}
}
