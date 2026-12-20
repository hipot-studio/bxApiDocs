<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\AiLimits;

use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\QuotaRecovery;

/**
 * Limit details of an employee for the limit wall, read from an element of data.users of
 * the platform response.
 *
 * Recovery is the latest reset of an exhausted blocking window or blockedUntil. Equal reset
 * instants use lexical window ids. A later blockedUntil has no associated window. Without a
 * confirmed recovery time the wall uses simplified details.
 */
final class SeatQuotaDetails
{
	private function __construct(
		/** The tariff as the platform sent it. */
		public readonly string $tier,
		/** 5h|week|month as the platform sent it; null when the platform names no window. */
		public readonly ?string $windowId,
		/** UTC. */
		public readonly DateTime $resetAt,
		/** The next tariff as the platform sent it. */
		public readonly ?string $nextTier,
	)
	{
	}

	public static function fromPlatformData(array $data): self|QuotaDetailsUnavailableReason
	{
		try
		{
			return self::interpret($data);
		}
		catch (\Throwable)
		{
			return QuotaDetailsUnavailableReason::Malformed;
		}
	}

	private static function interpret(array $data): self|QuotaDetailsUnavailableReason
	{
		$linked = $data['linked'] ?? null;
		if ($linked !== null && !is_bool($linked))
		{
			return QuotaDetailsUnavailableReason::Malformed;
		}

		if ($linked === false)
		{
			return QuotaDetailsUnavailableReason::Unlinked;
		}

		$tier = $data['tier'] ?? null;
		$nextTier = $data['nextTier'] ?? null;
		$exhaustedWindowId = $data['exhaustedWindowId'] ?? null;
		$mostLoadedWindowId = $data['mostLoadedWindowId'] ?? null;
		if (
			!is_string($tier)
			|| $tier === ''
			|| !self::isOptionalString($nextTier)
			|| !self::isOptionalString($exhaustedWindowId)
			|| !self::isOptionalString($mostLoadedWindowId)
		)
		{
			return QuotaDetailsUnavailableReason::Malformed;
		}

		[$resetAt, $windowId] = QuotaRecovery::fromPlatformData($data);

		if ($resetAt === null)
		{
			return QuotaDetailsUnavailableReason::NoResetAt;
		}

		return new self($tier, $windowId, $resetAt, $nextTier);
	}

	private static function isOptionalString(mixed $value): bool
	{
		return $value === null || is_string($value);
	}
}
