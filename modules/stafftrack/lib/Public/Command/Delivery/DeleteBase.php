<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Deletes a base and leaves its zones without one. A base an open issued route starts from is not deleted: the driver
 * is on the way from it. A base that is not stored is deleted already.
 */
class DeleteBase extends AbstractBaseCommand
{
	/**
	 * @return Result data `baseId`; errors {@see DeliveryErrorCode::BASE_IN_ROUTES} with the custom data `routes`
	 */
	public function execute(int $id): Result
	{
		$result = new Result();

		$routes = $this->writeUnderLock(function () use ($id): int
		{
			if (!isset($this->baseRepository()->lockModes([$id])[$id]))
			{
				return 0;
			}

			$routes = $this->routeBaseRepository()->countOpenRoutes($id, $this->today());
			if ($routes === 0)
			{
				$this->zoneRepository()->unbindBase($id);
				$this->baseRepository()->delete($id);
			}

			return $routes;
		});

		if ($routes === null)
		{
			return $this->busy();
		}

		if ($routes > 0)
		{
			return $result->addError(
				new Error('The base has open routes', DeliveryErrorCode::BASE_IN_ROUTES, ['routes' => $routes]),
			);
		}

		$this->notifyAllDates();

		return $result->setData(['baseId' => $id]);
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function routeBaseRepository(): RouteBaseRepository
	{
		return new RouteBaseRepository();
	}
}
