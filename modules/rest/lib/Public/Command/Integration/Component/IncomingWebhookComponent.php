<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration\Component;

final class IncomingWebhookComponent implements IntegrationComponent
{
	public function __construct(
		public readonly bool $regenerate = false,
	)
	{
	}
}
