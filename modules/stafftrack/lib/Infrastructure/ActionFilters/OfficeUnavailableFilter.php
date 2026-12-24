<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\ActionFilters;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\StaffTrack\Dictionary\OfficesAccess;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;

/**
 * Closes the ajax surface of the office directory by the same switch that hides the map page: while
 * offices are not released, the directory is not reachable around the page either.
 */
final class OfficeUnavailableFilter extends Base
{
	public const ERROR_CODE = 'STAFFTRACK_OFFICES_UNAVAILABLE';
	public const TARIFF_LOCKED_ERROR_CODE = 'STAFFTRACK_OFFICES_TARIFF_LOCKED';

	private readonly OfficesAvailabilityProvider $availability;

	public function __construct(?OfficesAvailabilityProvider $availability = null)
	{
		parent::__construct();

		$this->availability = $availability ?? new OfficesAvailabilityProvider();
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		$access = $this->availability->getAccess();
		if ($access === OfficesAccess::AVAILABLE)
		{
			return null;
		}

		$this->addError(
			$access === OfficesAccess::TARIFF_LOCKED
				? new Error('Offices are not available on the current tariff', self::TARIFF_LOCKED_ERROR_CODE)
				: new Error('Offices are not available', self::ERROR_CODE),
		);

		return new EventResult(EventResult::ERROR, null, null, $this);
	}
}
