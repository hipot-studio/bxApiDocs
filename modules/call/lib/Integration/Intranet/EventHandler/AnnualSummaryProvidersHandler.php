<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\Intranet\EventHandler;

use Bitrix\Call\Integration\Intranet\AnnualSummary\CallsCountDelivery;
use Bitrix\Call\Integration\Intranet\AnnualSummary\CallsCountProvider;
use Bitrix\Call\Integration\Intranet\AnnualSummary\ParsedCallsProvider;
use Bitrix\Intranet\Public\Event\OnInitSummaryProvidersEvent;
use Bitrix\Main\Loader;

/**
 * Declares the call metrics of the annual summary (calls BitrixGPT parsed, calls a person joined);
 * intranet picks the users to count. The collector sends the event from its constructor, before
 * the step reads its state, so the handler also delivers call.calls_count into the walk the update
 * marked ({@see CallsCountDelivery}).
 */
final class AnnualSummaryProvidersHandler
{
	/**
	 * @param CallsCountDelivery|null $delivery the seam of the tests; the event manager passes the event alone
	 */
	public static function handle(OnInitSummaryProvidersEvent $event, ?CallsCountDelivery $delivery = null): void
	{
		// The provider implements an intranet interface, so the module must be loaded to declare it.
		if (!Loader::includeModule('intranet'))
		{
			return;
		}

		$event->addProvider(new ParsedCallsProvider($event->getFrom(), $event->getTo()));
		$event->addProvider(new CallsCountProvider($event->getFrom(), $event->getTo()));

		($delivery ?? new CallsCountDelivery())->deliver();
	}
}
