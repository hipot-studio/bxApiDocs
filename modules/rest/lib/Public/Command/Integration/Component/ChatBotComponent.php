<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration\Component;

final class ChatBotComponent implements IntegrationComponent
{
	public function __construct(
		public readonly string $name = '',
		public readonly string $type = '',
		public readonly string $handlerUrl = '',
	)
	{
	}
}
