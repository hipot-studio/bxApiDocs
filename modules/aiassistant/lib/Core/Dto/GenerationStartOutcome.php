<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

/**
 * Facts about one attempt to start a generation, for the caller that decides what the user is
 * told: a refusal this module already published in the chat must not be announced again by the
 * client. The kind of refusal is not kept - no caller goes by it. On an accepted attempt
 * $userNotified carries no meaning.
 */
final class GenerationStartOutcome
{
	public const STATUS_ACCEPTED = 'accepted';
	public const STATUS_REFUSED = 'refused';
	public const STATUS_UNKNOWN = 'unknown';

	private function __construct(
		public readonly bool $accepted,
		public readonly bool $userNotified,
		public readonly string $status,
		public readonly ?string $contextId = null,
	)
	{
	}

	public static function accepted(?string $contextId = null): self
	{
		return new self(true, false, self::STATUS_ACCEPTED, $contextId);
	}

	public static function refused(bool $userNotified): self
	{
		return new self(false, $userNotified, self::STATUS_REFUSED);
	}

	public static function unknown(string $contextId): self
	{
		return new self(false, false, self::STATUS_UNKNOWN, $contextId);
	}
}
