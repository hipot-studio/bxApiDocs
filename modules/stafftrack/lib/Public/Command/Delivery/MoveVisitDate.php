<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\StopFieldsRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitEditor;

/**
 * The logist moves an unissued visit to another date, today or later, from the date he saw it on: the one edit of a
 * past date besides the marks. A visit with a stop and a visit without one take the same way: the stop leaves its
 * date, its driver and its place are dropped. The date of the visit is not checked against today: a past date is the
 * reason of the move. The rights to the deal are not needed, as for any edit of the logist. The new window, when the
 * logist changes it as well, is written in the same edit of the visit, with the window he saw.
 */
class MoveVisitDate
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param string $date `YYYY-MM-DD`, today of the user or later
	 * @param string $expectedDate the date of the visit the logist saw
	 * @param array|null $window `{from, to}`, minutes of the day or null; null keeps the window of the visit
	 * @param array|null $expectedWindow the window of the visit the logist saw, required with the window
	 * @param bool $onlyUnassigned refuse a visit that has an executor at the time of the move
	 * @param bool $returnIssued move an issued visit that is not marked: its stop returns to the plan and the visit
	 *     moves, or neither; without it an issued visit is refused, a marked one is refused as changed
	 * @return Result data `visitId`, `date` — `YYYY-MM-DD`; errors {@see DeliveryErrorCode::FIELD_INVALID} with
	 *     `customData.field`, {@see DeliveryErrorCode::VISIT_NOT_FOUND}, {@see DeliveryErrorCode::STOP_ISSUED},
	 *     {@see DeliveryErrorCode::STOP_CHANGED} with `customData.visitId`, {@see DeliveryErrorCode::BUSY},
	 *     {@see DeliveryErrorCode::ACTIVITY_DELETED}, {@see DeliveryErrorCode::VISIT_CANCELLED} when the manager
	 *     cancelled the visit while it stays in its run
	 */
	public function execute(
		int $visitId,
		string $date,
		string $expectedDate,
		?array $window = null,
		?array $expectedWindow = null,
		bool $onlyUnassigned = false,
		bool $returnIssued = false,
	): Result
	{
		$result = new Result();
		if ($date === $expectedDate)
		{
			return $result->addError(new Error(
				'The new date must differ from the original date',
				DeliveryErrorCode::FIELD_INVALID,
				['field' => StopFieldsRule::FIELD_DATE],
			));
		}

		$changes = ['date' => $date];
		$expected = ['date' => $expectedDate];
		if ($window !== null)
		{
			$changes['window'] = $window;
			$expected['window'] = $expectedWindow;
		}

		$edited = $this->editor()->editVisit($visitId, $changes, $expected, $onlyUnassigned, $returnIssued);
		if (!$edited->isSuccess())
		{
			return $result->addErrors($edited->getErrors());
		}

		return $result->setData(['visitId' => $visitId, 'date' => $date]);
	}

	protected function editor(): VisitEditor
	{
		return new VisitEditor($this->userId);
	}
}
