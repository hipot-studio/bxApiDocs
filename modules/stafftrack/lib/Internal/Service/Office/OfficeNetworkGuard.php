<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\Error;
use Bitrix\StaffTrack\Access\Model\OfficeModel;
use Bitrix\StaffTrack\Access\OfficeAccessController;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;

class OfficeNetworkGuard
{
	public function check(int $userId, int $officeId): ?Error
	{
		if ($userId <= 0 || $officeId <= 0 || !Feature::isWebPresenceFlagEnabled())
		{
			return self::accessDenied();
		}

		if ((new OfficeRepository())->getById($officeId) === null)
		{
			return new Error('Office not found', OfficeErrorCode::NOT_FOUND);
		}

		$canUpdate = OfficeAccessController::getInstance($userId)
			->check(OfficeAction::UPDATE, OfficeModel::createFromId($officeId))
		;

		return $canUpdate ? null : self::accessDenied();
	}

	private static function accessDenied(): Error
	{
		return new Error('Access to the network of the office denied', OfficeErrorCode::ACCESS_DENIED);
	}
}
