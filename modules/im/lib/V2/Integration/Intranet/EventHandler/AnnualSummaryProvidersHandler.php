<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Intranet\EventHandler;

use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\ActiveMonthCalculator;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\ChannelProvider;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\MessageIdRangeResolver;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\MessageProvider;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\MostActiveMonthMessagesProvider;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\MostActiveMonthProvider;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\ReactionProvider;
use Bitrix\Im\V2\Integration\Intranet\AnnualSummary\RunningWalkState;
use Bitrix\Intranet\Public\Event\OnInitSummaryProvidersEvent;
use Bitrix\Main\Loader;

/**
 * Handler for the intranet::onInitSummaryProviders event.
 *
 * Announces the im metrics of the annual summary; the users to count are chosen by intranet.
 */
final class AnnualSummaryProvidersHandler
{
	public static function onInitSummaryProviders(OnInitSummaryProvidersEvent $event): void
	{
		// The providers implement an intranet interface, so the module must be loaded to declare them.
		if (!Loader::includeModule('intranet'))
		{
			return;
		}

		$from = $event->getFrom();
		$to = $event->getTo();

		// One resolver for every provider that needs the bounds: they share its memo within a step.
		$idRangeResolver = new MessageIdRangeResolver();
		$activeMonthCalculator = new ActiveMonthCalculator($idRangeResolver);

		// The shared provider writes the old message metrics too; their own providers only finish a walk
		// that has fixed their ids in its list before the update.
		$runningProviderIds = (new RunningWalkState())->getProviderIds();

		$event->addProvider(new ChannelProvider($from, $to));

		// A walk without the shared provider in its list would leave the sent messages metric to no one.
		if (
			in_array(MessageProvider::PROVIDER_ID, $runningProviderIds, true)
			&& !in_array(MostActiveMonthProvider::PROVIDER_ID, $runningProviderIds, true)
		)
		{
			$event->addProvider(new MessageProvider($from, $to, $idRangeResolver));
		}

		$event->addProvider(new ReactionProvider($from, $to, $idRangeResolver));
		$event->addProvider(new MostActiveMonthProvider($from, $to, $activeMonthCalculator));

		if (in_array(MostActiveMonthMessagesProvider::PROVIDER_ID, $runningProviderIds, true))
		{
			$event->addProvider(new MostActiveMonthMessagesProvider($from, $to, $activeMonthCalculator));
		}
	}
}
