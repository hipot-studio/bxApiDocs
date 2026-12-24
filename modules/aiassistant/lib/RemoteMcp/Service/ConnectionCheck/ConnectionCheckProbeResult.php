<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service\ConnectionCheck;

final class ConnectionCheckProbeResult
{
	public function __construct(
		public readonly int $httpStatus,
		public readonly string $responseText,
		public readonly string $httpError,
		public readonly bool $requestFailed,
	)
	{
	}

	public function isSuccessfulHttpResponse(): bool
	{
		return $this->httpStatus >= 200 && $this->httpStatus < 300;
	}
}
