<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Intranet\EventHandler;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Summary;
use Bitrix\Intranet\Public\Event\OnInitSummaryProvidersEvent;
use Bitrix\Intranet\Public\Provider\AnnualSummary\SummaryProviderInterface;
use Bitrix\Vibecodeconnector\Internal\Integration\Intranet\AnnualSummary\CoworkSummaryProvider;

final class InitSummaryProviders
{
	public static function handle(OnInitSummaryProvidersEvent $event): void
	{
		if (!interface_exists(SummaryProviderInterface::class) || !class_exists(Summary::class))
		{
			return;
		}

		$event->addProvider(new CoworkSummaryProvider($event->getTo()));
	}
}
