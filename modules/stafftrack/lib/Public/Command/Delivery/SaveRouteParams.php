<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * The parameters of the routes for the whole portal: the working day, the time at a stop and the reserve for the road.
 */
class SaveRouteParams
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param int $dayFrom minutes from midnight
	 * @param int $dayTo minutes from midnight, after $dayFrom and not after the midnight of the next day
	 * @param int $serviceMinutes from 1 to 240
	 * @param int $reserve percent: 0…100 by 5
	 * @return Result data `params` — the saved {dayFrom, dayTo, serviceMinutes, reserve}; every wrong field is refused
	 *     by {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field` `workDay`, `serviceMinutes` or `reserve`
	 */
	public function execute(int $dayFrom, int $dayTo, int $serviceMinutes, int $reserve): Result
	{
		$result = new Result();

		if (!DistributionSettingsRepository::isWorkDay($dayFrom, $dayTo))
		{
			$result->addError($this->fieldError('workDay'));
		}

		if (!DistributionSettingsRepository::isServiceMinutes($serviceMinutes))
		{
			$result->addError($this->fieldError('serviceMinutes'));
		}

		if (!DistributionSettingsRepository::isReserve($reserve))
		{
			$result->addError($this->fieldError('reserve'));
		}

		if (!$result->isSuccess())
		{
			return $result;
		}

		$params = [
			'dayFrom' => $dayFrom,
			'dayTo' => $dayTo,
			'serviceMinutes' => $serviceMinutes,
			'reserve' => $reserve,
		];
		if (!(new DistributionSettingsRepository())->saveRouteParams($params))
		{
			return $result->addError(new Error('Route settings are being updated'));
		}

		return $result->setData(['params' => $params]);
	}

	private function fieldError(string $field): Error
	{
		return new Error('The parameter of the routes is invalid', DeliveryErrorCode::FIELD_INVALID, [
			'field' => $field,
		]);
	}
}
