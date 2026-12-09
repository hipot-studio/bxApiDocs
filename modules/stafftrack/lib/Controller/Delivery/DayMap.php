<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Public\Provider\Delivery\DayMapProvider;

/**
 * The map of a day of the deliveries section: stafftrack.Delivery.DayMap.*. The defaults of the base controller
 * (Authentication, Csrf) stay and the section filter is appended to them; the map is only read.
 *
 * The date comes as `YYYY-MM-DD`; a date in any other form is refused as a missing parameter.
 */
class DayMap extends Controller
{
	private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/';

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
	 * @param string $date `YYYY-MM-DD`
	 * @return array|null {zones, points} as {@see DayMapProvider::get()} gives them
	 */
	#[CloseSession]
	public function getAction(string $date): ?array
	{
		$mapDate = $this->readDate($date);
		if ($mapDate === null)
		{
			return null;
		}

		return (new DayMapProvider($this->userId))->get($mapDate);
	}

	/**
	 * @return Date|null null, with the error added, when the value is not a date
	 */
	private function readDate(string $value): ?Date
	{
		if (
			!preg_match(self::DATE_PATTERN, $value, $matches)
			|| !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1])
		)
		{
			$this->addError(new Error('The date is not in the YYYY-MM-DD form', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		return new Date($value, 'Y-m-d');
	}
}
