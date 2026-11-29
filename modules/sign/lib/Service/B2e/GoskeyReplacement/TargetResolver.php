<?php

namespace Bitrix\Sign\Service\B2e\GoskeyReplacement;

use Bitrix\Sign\Item\B2e\GoskeyReplacement\Connection;
use Bitrix\Sign\Item\B2e\GoskeyReplacement\ConnectionState;
use Bitrix\Sign\Type\ProviderCode;

/**
 * Pure fitness and target-selection rules for GosKey auto-replacement (ALG-01).
 */
final class TargetResolver
{
	public const UNKNOWN = 'UNKNOWN';
	public const UNFIT = 'UNFIT';
	public const FIT = 'FIT';

	/**
	 * @return self::UNKNOWN|self::UNFIT|self::FIT
	 */
	public function classify(ConnectionState $state): string
	{
		if (!$state->exists)
		{
			return self::UNKNOWN;
		}

		if ($state->deleted)
		{
			return self::UNFIT;
		}

		if ($this->isExpiredAt($state->expires))
		{
			return self::UNFIT;
		}

		return self::FIT;
	}

	/**
	 * @param list<Connection> $connections live set of one tax id
	 */
	public function resolveTarget(
		array $connections,
		bool $goskeyLiteAvailable,
		bool $isGoskeyLiteRestricted,
	): ?Connection
	{
		$liteAllowed = $this->isGoskeyLiteAllowed($goskeyLiteAvailable, $isGoskeyLiteRestricted);
		$candidates = [];
		foreach ($connections as $connection)
		{
			if ($this->isCandidate($connection, $liteAllowed))
			{
				$candidates[] = $connection;
			}
		}

		if ($candidates === [])
		{
			return null;
		}

		usort($candidates, $this->compareCandidates(...));

		return $candidates[0];
	}

	private function isGoskeyLiteAllowed(bool $goskeyLiteAvailable, bool $isGoskeyLiteRestricted): bool
	{
		return $goskeyLiteAvailable && !$isGoskeyLiteRestricted;
	}

	private function isCandidate(Connection $connection, bool $liteAllowed): bool
	{
		if (!ProviderCode::isGoskeyProvider($connection->code))
		{
			return false;
		}

		if ($this->isExpiredAt($connection->expires?->getTimestamp()))
		{
			return false;
		}

		return $connection->code !== ProviderCode::GOS_KEY_LITE || $liteAllowed;
	}

	private function isExpiredAt(?int $expires): bool
	{
		if ($expires === null)
		{
			return false;
		}

		return floor(($expires - time()) / 86400) < 1;
	}

	private function compareCandidates(Connection $left, Connection $right): int
	{
		$liteCmp = (int)($right->code === ProviderCode::GOS_KEY_LITE)
			<=> (int)($left->code === ProviderCode::GOS_KEY_LITE)
		;
		if ($liteCmp !== 0)
		{
			return $liteCmp;
		}

		$dateCmp = $this->dateCreateSortValue($right) <=> $this->dateCreateSortValue($left);
		if ($dateCmp !== 0)
		{
			return $dateCmp;
		}

		return $right->uid <=> $left->uid;
	}

	private function dateCreateSortValue(Connection $connection): int
	{
		return $connection->dateCreate?->getTimestamp() ?? PHP_INT_MIN;
	}
}
