<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\ActionFilter;

use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Event;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestConflictException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\RestFeatureAvailability;

final class FeatureGate extends Base
{
	public function __construct(private readonly RestFeatureAvailability $feature)
	{
		parent::__construct();
	}

	/**
	 * @throws RestConflictException
	 */
	public function onBeforeAction(Event $event): null
	{
		$refusalCode = $this->feature->getRefusalCode();
		if ($refusalCode !== null)
		{
			throw new RestConflictException($refusalCode);
		}

		return null;
	}
}
