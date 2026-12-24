<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

final class CallbackCorrelation
{
	public const SOURCE_BODY = 'body';
	public const SOURCE_QUERY = 'query';

	public const REASON_MISSING = 'missing';
	public const REASON_INVALID = 'invalid';
	public const REASON_EXPIRED = 'expired';
	public const REASON_CONFLICT = 'conflict';

	public function __construct(
		public readonly ?string $requestId,
		public readonly ?string $source,
		public readonly ?string $reason,
		public readonly bool $bodyUuidRejected = false,
	)
	{}

	public function isCorrelated(): bool
	{
		return $this->requestId !== null;
	}
}
