<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration\Component;

final class OutgoingEventsComponent implements IntegrationComponent
{
	public function __construct(
		public readonly string $handlerUrl = '',
		public readonly array $events = [],
	)
	{
	}
}
