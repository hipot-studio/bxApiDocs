<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;

class SetDriverColor
{
	private const COLOR_PATTERN = '/^#[0-9a-f]{6}$/i';

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @return Result data `runId`
	 */
	public function execute(int $runId, int $driverId, string $color): Result
	{
		$result = new Result();

		$run = (new RunRepository())->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($driverId <= 0 || preg_match(self::COLOR_PATTERN, $color) !== 1)
		{
			return $result->addError(new Error('The color is not valid', DeliveryErrorCode::COLOR_INVALID));
		}

		if (!$this->isIntranetUser($driverId))
		{
			return $result->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		(new DriverRepository())->setColor($driverId, strtolower($color));
		RunChangeNotifier::getInstance()->addViewAllDates();

		return $result->setData(['runId' => $runId]);
	}

	protected function isIntranetUser(int $id): bool
	{
		return UserService::isIntranetUser($id);
	}
}
