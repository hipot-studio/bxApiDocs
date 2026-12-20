<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\AiLimits;

use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\QuotaRecovery;

/**
 * Limit details of the portal for the limit wall, read from data of the platform response.
 *
 * Recovery is the latest reset of an exhausted blocking window or blockedUntil. Unknown window
 * ids are preserved, equal instants use lexical ids, and a later blockedUntil has no window.
 * Without a confirmed recovery time the wall uses simplified details.
 */
final class PortalQuotaDetails
{
	private function __construct(
		/** day|week|month or an id unknown to the code; null when the window is hidden. */
		public readonly ?string $windowId,
		/** UTC. */
		public readonly DateTime $resetAt,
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
		[$resetAt, $windowId] = QuotaRecovery::fromPlatformData($data);

		if ($resetAt === null)
		{
			return QuotaDetailsUnavailableReason::NoResetAt;
		}

		return new self($windowId, $resetAt);
	}
}
