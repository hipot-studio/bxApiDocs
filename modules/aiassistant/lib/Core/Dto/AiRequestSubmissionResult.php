<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

final class AiRequestSubmissionResult
{
	public const STATUS_ACCEPTED = 'accepted';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_UNKNOWN = 'unknown';

	private function __construct(
		public readonly string $status,
		public readonly ?string $contextId,
		public readonly ?string $errorCode,
	)
	{
	}

	public static function accepted(string $contextId): self
	{
		return new self(self::STATUS_ACCEPTED, $contextId, null);
	}

	public static function rejected(?string $contextId, string $errorCode): self
	{
		return new self(self::STATUS_REJECTED, $contextId, $errorCode);
	}

	public static function unknown(?string $contextId, string $errorCode): self
	{
		return new self(self::STATUS_UNKNOWN, $contextId, $errorCode);
	}

	public function isAccepted(): bool
	{
		return $this->status === self::STATUS_ACCEPTED;
	}
}
