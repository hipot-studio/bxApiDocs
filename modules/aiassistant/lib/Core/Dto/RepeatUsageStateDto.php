<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

/**
 * Result of a single read of the hidden repeat params. A snapshot counts as trusted only together
 * with its version marker, and the pairing is re-checked by the callers, so the constructor stays
 * able to build a tampered state for those checks to catch.
 */
final class RepeatUsageStateDto
{
	public function __construct(
		public readonly bool $hasTrustedRepeatMarker,
		public readonly ?RepeatUsageContextDto $context,
	)
	{
	}

	public static function absent(): self
	{
		return new self(hasTrustedRepeatMarker: false, context: null);
	}

	public static function trusted(RepeatUsageContextDto $context): self
	{
		return new self(hasTrustedRepeatMarker: true, context: $context);
	}
}
