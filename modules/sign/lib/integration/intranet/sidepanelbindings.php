<?php

declare(strict_types=1);

namespace Bitrix\Sign\Integration\Intranet;

use Bitrix\Intranet\Public\Event\OnCollectSidePanelBindingsEvent;

final class SidePanelBindings
{
	public static function onCollectSidePanelBindings(OnCollectSidePanelBindingsEvent $event): void
	{
		$event->addExtension('sign.v2.sidepanel.bindings');
	}
}
