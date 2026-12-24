<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitSlotRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitSlotRule;

/**
 * The slots of the time of a visit the portal offers, for the whole portal. Any user of the deliveries section edits
 * the list: it is common and tells nothing about anybody.
 */
class SaveVisitSlots
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param mixed $slots a list of {from, to} in minutes from midnight, as {@see VisitSlotRule} reads it
	 * @return Result data `slots` — the saved list, sorted; a list that breaks the rule is refused by
	 *     {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field` `slots`, and nothing is saved
	 */
	public function execute(mixed $slots): Result
	{
		$result = new Result();

		$slots = (new VisitSlotRule())->read($slots);
		if ($slots === null)
		{
			return $result->addError(
				new Error('The slots of the time of a visit are invalid', DeliveryErrorCode::FIELD_INVALID, [
					'field' => 'slots',
				]),
			);
		}

		(new VisitSlotRepository())->save($slots);

		return $result->setData(['slots' => $slots]);
	}
}
