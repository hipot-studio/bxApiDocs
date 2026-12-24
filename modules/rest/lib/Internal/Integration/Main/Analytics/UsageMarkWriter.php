<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Main\Analytics;

use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Rest\Internal\Entity\UsageDirection;

class UsageMarkWriter
{
	private const TOOL = 'rest';
	private const CATEGORY = 'runtime';

	public function write(UsageDirection $direction): void
	{
		$this->createEvent($direction)->send();
	}

	public function createEvent(UsageDirection $direction): AnalyticsEvent
	{
		return
			(new AnalyticsEvent($this->getEventName($direction), self::TOOL, self::CATEGORY))
				->setUserId(0)
				// the constructor takes the user agent of the current request, a mark must not carry the user
				->setUserAgent('')
				->markAsSuccess()
		;
	}

	private function getEventName(UsageDirection $direction): string
	{
		return match ($direction)
		{
			UsageDirection::Incoming => 'method_call',
			UsageDirection::Outgoing => 'event_send',
		};
	}
}
