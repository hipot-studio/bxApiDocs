<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

use Bitrix\BIConnector\Access\Rls\RlsAccess;
use Bitrix\BIConnector\Access\Rls\RlsAccessContext;
use Bitrix\BIConnector\Access\Rls\RlsConditionCollection;
use Bitrix\BIConnector\Access\Table\RlsAccessDecision;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Error;

/**
 * What the reading of one table has to do with the rows: nothing, apply the condition, or refuse.
 */
final class RlsScope
{
	public const REASON_CONTEXT_MISSING = 'CONTEXT_MISSING';
	public const REASON_STATUS_UNEXPECTED = 'STATUS_UNEXPECTED';
	public const REASON_CONNECTOR_UNSUPPORTED = 'CONNECTOR_UNSUPPORTED';
	public const REASON_FIELD_MISMATCH = 'FIELD_MISMATCH';
	public const REASON_DIALECT_UNSUPPORTED = 'DIALECT_UNSUPPORTED';
	public const REASON_COMPILE_FAILED = 'COMPILE_FAILED';
	public const REASON_UNIONS_UNSUPPORTED = 'UNIONS_UNSUPPORTED';
	public const REASON_ONE_C_UNEXPRESSIBLE = 'ONE_C_UNEXPRESSIBLE';
	public const REASON_LINK_TOO_WIDE = 'LINK_TOO_WIDE';

	public const ERROR_CODE = RlsAccessDecision::ERROR_UNAVAILABLE;

	public const LOG_INTERVAL = 3600;
	public const LOG_MARK_DIR = '/biconnector/rls_refusal_log';

	private const STATE_NONE = 'none';
	private const STATE_RESTRICTED = 'restricted';
	private const STATE_REFUSED = 'refused';

	private const LOG_SOURCE = 'row_condition';

	private function __construct(
		private readonly string $state,
		private readonly ?RlsConditionCollection $predicate = null,
		private readonly ?string $rowFingerprint = null,
		private readonly ?string $reason = null,
	)
	{
	}

	public static function forTable(string $tableCode): self
	{
		if (!RlsAccessContext::isGated())
		{
			return new self(self::STATE_NONE);
		}

		$access = RlsAccessContext::get($tableCode);
		if ($access === null)
		{
			return new self(self::STATE_REFUSED, reason: self::REASON_CONTEXT_MISSING);
		}

		return match ($access->getStatus())
		{
			RlsAccess::UNRESTRICTED => new self(self::STATE_NONE),
			RlsAccess::RESTRICTED => new self(
				self::STATE_RESTRICTED,
				$access->getConditions(),
				$access->getRowFingerprint(),
			),
			default => new self(self::STATE_REFUSED, reason: self::REASON_STATUS_UNEXPECTED),
		};
	}

	/**
	 * Refuses the reading of the table and leaves a trace of it in the event log.
	 *
	 * The reasons hold until the rule or the dataset is changed, so every chart request would repeat the same
	 * record: a table and a reason are logged once per LOG_INTERVAL.
	 *
	 * @param string $reason One of REASON_*.
	 */
	public static function refuse(string $tableCode, string $reason): self
	{
		self::logOncePerInterval($tableCode, $reason);

		return new self(self::STATE_REFUSED, reason: $reason);
	}

	private static function logOncePerInterval(string $tableCode, string $reason): void
	{
		try
		{
			$cache = Cache::createInstance();
			if ($cache->initCache(self::LOG_INTERVAL, md5($tableCode . '|' . $reason), self::LOG_MARK_DIR))
			{
				return;
			}
			$cache->startDataCache();
			$cache->endDataCache(['loggedAt' => time()]);

			Logger::logWarning(
				[new Error(self::ERROR_CODE)],
				[
					'source' => self::LOG_SOURCE,
					'tableCode' => $tableCode,
					'reason' => $reason,
				],
			);
		}
		catch (\Throwable)
		{
			// The refusal stands even when the journal fails.
		}
	}

	public function isNone(): bool
	{
		return $this->state === self::STATE_NONE;
	}

	public function isRestricted(): bool
	{
		return $this->state === self::STATE_RESTRICTED;
	}

	public function isRefused(): bool
	{
		return $this->state === self::STATE_REFUSED;
	}

	public function getConditions(): ?RlsConditionCollection
	{
		return $this->predicate;
	}

	public function getRowFingerprint(): ?string
	{
		return $this->rowFingerprint;
	}

	public function getReason(): ?string
	{
		return $this->reason;
	}

	public function getCacheKey(): string
	{
		if ($this->isRestricted())
		{
			return self::STATE_RESTRICTED . ':' . $this->rowFingerprint;
		}

		return $this->state;
	}
}
