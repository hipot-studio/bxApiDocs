<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Intranet\AnnualSummary;

use Bitrix\Intranet\Public\Event\OnInitSummaryProvidersEvent;

final class EventHandler
{
	public static function onInitSummaryProviders(OnInitSummaryProvidersEvent $event): void
	{
		if (!class_exists(AnnualSummaryProvider::class))
		{
			return;
		}

		$event->addProvider(new AnnualSummaryProvider($event->getFrom(), $event->getTo()));
	}
}
