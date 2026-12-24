<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitSlotRepository;

/**
 * The slots of the time of a visit the portal offers, for the deliveries section and for the form of the activity
 * "Visit" in CRM. The list is common to the portal and tells nothing about anybody, so it is read without a check of
 * rights; a caller needs no other class of stafftrack to read it.
 */
class VisitSlotProvider
{
	/**
	 * @return list<array{from: int, to: int}> minutes from midnight, sorted by the start and then by the end;
	 *     the default set until the list is saved
	 */
	public function list(): array
	{
		return $this->repository()->list();
	}

	protected function repository(): VisitSlotRepository
	{
		return new VisitSlotRepository();
	}
}
