<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

final readonly class CallerContext
{
	public string $correlationId;

	public function __construct(
		public int $userId,
		public string $portalKey,
		public string $callerKey,
		public ?string $appId,
		public string $channel,
		?string $correlationId = null,
	)
	{
		if (
			$userId <= 0 || $portalKey === '' || $callerKey === '' || $appId === ''
			|| !in_array($channel, ['rest', 'mcp'], true)
		)
		{
			throw new \InvalidArgumentException('Authenticated caller identity is required.');
		}
		$correlationId ??= self::newCorrelationId();
		if (preg_match('/^[a-f0-9]{32}$/D', $correlationId) !== 1)
		{
			throw new \InvalidArgumentException('Correlation id is invalid.');
		}
		$this->correlationId = $correlationId;
	}

	public static function newCorrelationId(): string
	{
		return bin2hex(random_bytes(16));
	}
}
