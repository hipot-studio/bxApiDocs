<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck;

final class ConnectionCheckFailure
{
	public function __construct(
		public readonly string $category,
		public readonly string $code,
		public readonly string $message,
		public readonly ?int $httpStatus = null,
		public readonly ?string $providerCode = null,
	)
	{
	}
}
