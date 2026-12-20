<?php

namespace Bitrix\Mail\Integration\Intranet;

use Bitrix\Intranet\Public\Event\OnCollectSidePanelBindingsEvent;
use Bitrix\Mail\Helper\Config\Feature;

final class SidePanelBindings
{
	/**
	 * A letter opens in a slider from any page of the portal, and the rule intranet keeps for its address shows the
	 * loader of the legacy form: with the reading form on, its skeleton takes the place of that loader.
	 */
	public static function onCollectSidePanelBindings(OnCollectSidePanelBindingsEvent $event): void
	{
		if (Feature::isReadRedesignAvailable())
		{
			$event->addExtension('mail.sidepanel-bindings');
		}
	}
}
