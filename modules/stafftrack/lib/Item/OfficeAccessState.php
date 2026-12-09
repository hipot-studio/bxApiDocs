<?php

namespace Bitrix\StaffTrack\Item;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;

/**
 * What the screen of access to the staff of an office shows: the mode, the number of the people assigned to the
 * office, every request waiting for a decision and the first page of the open accesses, with the full numbers of
 * both lists. In an office open to everyone both lists are empty, while the accesses kept for the request mode are
 * still counted. The moments are unix seconds, and a text a person has not filled in is an empty string.
 */
class OfficeAccessState implements Arrayable
{
	/**
	 * @param list<array{
	 *     id: int,
	 *     revision: int,
	 *     userId: int,
	 *     name: string,
	 *     avatar: string,
	 *     workPosition: string,
	 *     departmentName: string,
	 *     requestedAt: int,
	 *     isOwn: bool,
	 * }> $requests the earliest first; isOwn - the request of the reader, which the reader cannot decide
	 * @param list<array{
	 *     id: int,
	 *     revision: int,
	 *     userId: int,
	 *     name: string,
	 *     avatar: string,
	 *     workPosition: string,
	 *     method: string,
	 *     grantedById: int,
	 *     grantedByName: string,
	 *     grantedAt: int,
	 *     seesWithoutGrant: bool,
	 * }> $grants the latest first; method - a value of {@see \Bitrix\StaffTrack\Dictionary\OfficeAccessGrantMethod};
	 *     grantedByName - empty once the author is removed from the portal, while a deactivated author keeps the
	 *     name; seesWithoutGrant - the person sees the staff without the access as well
	 * @param array{decidedAt: int, id: int}|null $grantsCursor where the next page of the accesses starts; null when
	 *     the first page is the whole list
	 */
	public function __construct(
		public int $officeId,
		public string $officeTitle,
		public OfficeStaffVisibility $staffVisibility,
		public int $assignedCount,
		public array $requests,
		public int $requestsCount,
		public array $grants,
		public ?array $grantsCursor,
		public int $grantsCount,
	) {}

	public function toArray(): array
	{
		return [
			'officeId' => $this->officeId,
			'officeTitle' => $this->officeTitle,
			'staffVisibility' => $this->staffVisibility->value,
			'assignedCount' => $this->assignedCount,
			'requests' => $this->requests,
			'requestsCount' => $this->requestsCount,
			'grants' => $this->grants,
			'grantsCursor' => $this->grantsCursor,
			'grantsCount' => $this->grantsCount,
		];
	}
}
