<?php

namespace Bitrix\Location\Controller\ActionFilter;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

final class CheckWritePermission extends Base
{
	public const ERROR_ACCESS_DENIED = 'location_write_access_denied';

	private const MODULE_ID = 'location';
	private const WRITE_RIGHT = 'W';

	/**
	 * Denies the action to the current user whose right to the location module is lower than write.
	 *
	 * @param Event $event
	 * @return EventResult|null
	 */
	public function onBeforeAction(Event $event): ?EventResult
	{
		if (\CMain::GetGroupRight(self::MODULE_ID) < self::WRITE_RIGHT)
		{
			$this->addError(new Error('Access denied', self::ERROR_ACCESS_DENIED));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		return null;
	}
}
