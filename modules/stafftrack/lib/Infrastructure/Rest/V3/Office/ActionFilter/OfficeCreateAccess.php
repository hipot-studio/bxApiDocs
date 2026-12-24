<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\ActionFilter;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Event;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficeResultErrorMap;
use Bitrix\StaffTrack\Public\Provider\OfficeProvider;

final class OfficeCreateAccess extends Base
{
	public function __construct(
		private readonly OfficeProvider $officeProvider = new OfficeProvider(),
	)
	{
		parent::__construct();
	}

	/**
	 * @throws RestAccessDeniedException
	 */
	public function onBeforeAction(Event $event): null
	{
		if (!$this->officeProvider->canCreateOfficeByCoordinates((int)CurrentUser::get()->getId()))
		{
			throw new RestAccessDeniedException(OfficeResultErrorMap::REASON_CREATE);
		}

		return null;
	}
}
