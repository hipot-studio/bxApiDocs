<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

final class MainEventSender implements DeliveryAwareSenderInterface
{
	public function send(BizprocEvent $event): void
	{
		$event->toAnalyticsEvent()->send();
	}

	/**
	 * The check AnalyticsEvent::send() makes before it writes anything. Asked on every call and kept nowhere: the
	 * constant may be defined later in the process.
	 */
	public function isDeliverable(): bool
	{
		return \defined('ANALYTICS_V2_FILENAME') && is_writable(ANALYTICS_V2_FILENAME);
	}
}
