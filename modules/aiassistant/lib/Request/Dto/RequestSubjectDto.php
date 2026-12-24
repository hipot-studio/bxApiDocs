<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Dto;

final class RequestSubjectDto
{
	public const PINNED_CONTEXT_PARAM = 'pinnedContext';

	public function __construct(
		public readonly int $userId,
		public readonly array $payload = [],
	)
	{
	}

	public function withoutPayloadKey(string $key): ?self
	{
		$payload = $this->payload;
		unset($payload[$key]);

		return $payload === [] ? null : new self($this->userId, $payload);
	}
}
