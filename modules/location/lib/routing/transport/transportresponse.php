<?php

namespace Bitrix\Location\Routing\Transport;

final class TransportResponse
{
	public const FAILURE_TIMEOUT = 'timeout';
	public const FAILURE_NETWORK = 'network';

	/**
	 * @param ?string $failure self::FAILURE_TIMEOUT or self::FAILURE_NETWORK when no HTTP answer was received
	 */
	public function __construct(
		private readonly int $status,
		private readonly ?array $body,
		private readonly ?string $failure = null,
	)
	{
	}

	public function getStatus(): int
	{
		return $this->status;
	}

	public function getBody(): ?array
	{
		return $this->body;
	}

	public function getFailure(): ?string
	{
		return $this->failure;
	}
}
