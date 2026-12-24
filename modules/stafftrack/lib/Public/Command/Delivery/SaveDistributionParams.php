<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * The working day of the drivers and the time at a stop the goals that build routes count with, for the whole portal.
 */
class SaveDistributionParams
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param int $dayFrom minutes from midnight
	 * @param int $dayTo minutes from midnight, after $dayFrom and not after the midnight of the next day
	 * @param int $serviceMinutes from 1 to 240
	 * @return Result data `params` — the saved {dayFrom, dayTo, serviceMinutes}; every wrong field is refused by
	 *     {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field` `workDay` or `serviceMinutes`
	 */
	public function execute(int $dayFrom, int $dayTo, int $serviceMinutes): Result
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

		if (!$result->isSuccess())
		{
			return $result;
		}

		$params = ['dayFrom' => $dayFrom, 'dayTo' => $dayTo, 'serviceMinutes' => $serviceMinutes];
		if (!(new DistributionSettingsRepository())->saveParams($params))
		{
			return $result->addError(new Error('Route settings are being updated'));
		}

		return $result->setData(['params' => $params]);
	}

	private function fieldError(string $field): Error
	{
		return new Error('The parameter of the distribution is invalid', DeliveryErrorCode::FIELD_INVALID, [
			'field' => $field,
		]);
	}
}
