<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Im;

final class ChatBotData
{
	public function __construct(
		public readonly string $type,
		public readonly string $name,
		public readonly string $appId,
		public readonly string $handlerUrl,
		public readonly ?string $messageChangeHandlerUrl = null,
		public readonly ?string $code = null,
	)
	{
	}
}
