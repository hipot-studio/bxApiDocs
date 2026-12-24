<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Public\Command\Delivery\DeleteZone;
use Bitrix\StaffTrack\Public\Command\Delivery\SaveZone;
use Bitrix\StaffTrack\Public\Provider\Delivery\OutsideZonesProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ZoneProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ZoneStopCountProvider;

/**
 * Zones of the deliveries section: stafftrack.Delivery.Zone.*. The defaults of the base controller (Authentication,
 * Csrf) stay, the section filter is appended to them, and the actions that change state are bound to POST.
 */
class Zone extends Controller
{
	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * @return array{zones: array}
	 */
	#[CloseSession]
	public function listAction(): array
	{
		return ['zones' => (new ZoneProvider())->list()];
	}

	/**
	 * The places from today on, over every date, that lie in no zone ({@see OutsideZonesProvider}); today is the day
	 * of the time zone of the user.
	 *
	 * @return array{stops: list<array>, withoutCoordinates: int, limited: bool}
	 */
	#[CloseSession]
	public function outsideAction(): array
	{
		return (new OutsideZonesProvider($this->userId))->list(
			Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId)),
		);
	}

	/**
	 * @param array $zone {id?, title, color, parts, driverIds?}
	 * @return array{zone: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function saveAction(array $zone): ?array
	{
		$result = (new SaveZone($this->userId))->execute($zone);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['zone' => $result->getData()['zone']];
	}

	/**
	 * The stops the zone placed that its deletion warns about ({@see ZoneStopCountProvider}).
	 *
	 * @return array{stopCount: int}|null
	 */
	#[CloseSession]
	public function countStopsAction(int $zoneId): ?array
	{
		$result = (new ZoneStopCountProvider($this->userId))->count($zoneId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['stopCount' => $result->getData()['stopCount']];
	}

	/**
	 * Deletes the zone with its drivers; a zone that is not stored is deleted already.
	 *
	 * @return array{zoneId: int}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function deleteAction(int $zoneId): ?array
	{
		$result = (new DeleteZone($this->userId))->execute($zoneId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['zoneId' => $result->getData()['zoneId']];
	}
}
