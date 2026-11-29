<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\Rls\RlsAccess;
use Bitrix\BIConnector\Access\Rls\RlsAccessContext;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Repository\SupersetUserRepository;
use Bitrix\BIConnector\Internal\Repository\RowRuleLinkRepository;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Error;

/**
 * Checks a data or explain request of the BI Builder endpoint against the rules on the rows: the portal
 * computes the access of the viewer to the table itself and compares it with the fingerprint the plugin sent.
 * The table of outcomes is a contract with the Trino plugin and Superset.
 */
final class RlsAccessGate
{
	public const LOG_SOURCE = 'row_access_gate';

	/** The cache directory of the marks of journaled refusals. */
	public const LOG_MARK_DIR = '/biconnector/rls_access_gate_log';

	/**
	 * A refusal is journaled once an hour per table and reason: a failure repeats on every request of every
	 * viewer, and the journal must not swell at the moment of the failure.
	 */
	private const LOG_INTERVAL = 3600;

	/** The service account of Superset: let in by the BI key, it reads without conditions. */
	private const SERVICE_LOGIN = 'admin';

	private const LOGIN_PATTERN = '/^[0-9a-f]{16}$/';

	private const REASON_EXCEPTION = 'EXCEPTION';

	private SupersetUserRepository $users;

	/** @var \Closure(int, string): RlsAccess */
	private \Closure $rlsAccess;

	/** @var \Closure(string): bool */
	private \Closure $hasLinks;

	/**
	 * @param SupersetUserRepository|null $users
	 * @param \Closure|null $rlsAccess fn(int $userId, string $tableCode): RlsAccess
	 * @param \Closure|null $hasLinks fn(string $tableCode): bool
	 */
	public function __construct(
		?SupersetUserRepository $users = null,
		?\Closure $rlsAccess = null,
		?\Closure $hasLinks = null,
	)
	{
		$this->users = $users ?? new SupersetUserRepository();
		$this->rlsAccess = $rlsAccess
			?? static fn(int $userId, string $tableCode): RlsAccess =>
				(new AccessController($userId))->getRlsAccess([$tableCode])[$tableCode]
		;
		$this->hasLinks = $hasLinks ?? RowRuleLinkRepository::existsForTable(...);
	}

	/**
	 * Also hands the outcome on to RlsAccessContext. The hit is marked as gated on the same reading of the flag
	 * the decision is made on, before the decision: a reader that finds the mark and no record for its table
	 * refuses, so a check that failed to record anything closes the rows instead of opening them.
	 */
	public function check(
		string $tableCode,
		?string $login,
		?string $loginSign,
		string $key,
		RlsProtocolRequest $request,
	): RlsAccessDecision
	{
		try
		{
			if (!Feature::isRowRulesEnabled())
			{
				return RlsAccessDecision::skip();
			}

			RlsAccessContext::markGated();

			$decision = $this->evaluate($tableCode, $login, $loginSign, $key, $request);
		}
		catch (\Throwable)
		{
			self::logUnavailable($tableCode, self::REASON_EXCEPTION);

			return RlsAccessDecision::refuse(RlsAccessDecision::ERROR_UNAVAILABLE);
		}

		$access = $decision->getRlsAccess();
		if ($access !== null)
		{
			RlsAccessContext::set($tableCode, $access);
		}

		return $decision;
	}

	private function evaluate(
		string $tableCode,
		?string $login,
		?string $loginSign,
		string $key,
		RlsProtocolRequest $request,
	): RlsAccessDecision
	{
		$access = $this->resolveAccess($tableCode, $login, $loginSign, $key);
		if ($access === null)
		{
			// Nobody to compute the condition for. A rule link of any role is a superset of "restricted for
			// someone", so such a table is closed to a request without a viewer.
			return ($this->hasLinks)($tableCode)
				? RlsAccessDecision::refuse(RlsAccessDecision::ERROR_REQUIRED)
				: RlsAccessDecision::allow(RlsAccess::unrestricted())
			;
		}

		return $this->decide($tableCode, $access, $request);
	}

	/**
	 * @return RlsAccess|null Null when the request names no viewer the portal can vouch for.
	 */
	private function resolveAccess(string $tableCode, ?string $login, ?string $loginSign, string $key): ?RlsAccess
	{
		if ($login === null || !LoginSignature::isValid($key, $login, $loginSign))
		{
			return null;
		}

		if ($login === self::SERVICE_LOGIN)
		{
			return RlsAccess::unrestricted();
		}

		if (!preg_match(self::LOGIN_PATTERN, $login))
		{
			return null;
		}

		$userId = $this->users->getUserIdByLogin($login);
		if ($userId === null)
		{
			return null;
		}

		return ($this->rlsAccess)($userId, $tableCode);
	}

	private function decide(string $tableCode, RlsAccess $access, RlsProtocolRequest $request): RlsAccessDecision
	{
		$expectedFingerprint = $request->getExpectedFingerprint();

		switch ($access->getStatus())
		{
			case RlsAccess::UNRESTRICTED:
				return $expectedFingerprint === null
					? RlsAccessDecision::allow($access)
					: RlsAccessDecision::refuse(RlsAccessDecision::ERROR_CHANGED)
				;

			case RlsAccess::RESTRICTED:
				if (!$request->isCapable())
				{
					return RlsAccessDecision::refuse(RlsAccessDecision::ERROR_REQUIRED);
				}

				$rowFingerprint = (string)$access->getRowFingerprint();

				return $rowFingerprint !== '' && $expectedFingerprint === $rowFingerprint
					? RlsAccessDecision::allow($access)
					: RlsAccessDecision::refuse(RlsAccessDecision::ERROR_CHANGED)
				;

			case RlsAccess::NO_ACCESS:
				// Without the capability the table axis stays with the plugin, which strikes the table out of its
				// lists itself.
				return $request->isCapable()
					? RlsAccessDecision::refuse(RlsAccessDecision::ERROR_CHANGED)
					: RlsAccessDecision::allow(RlsAccess::unrestricted())
				;

			case RlsAccess::FAILED:
				self::logUnavailable($tableCode, (string)$access->getErrorCode());

				return RlsAccessDecision::refuse(RlsAccessDecision::ERROR_UNAVAILABLE);
		}

		self::logUnavailable($tableCode, $access->getStatus());

		return RlsAccessDecision::refuse(RlsAccessDecision::ERROR_UNAVAILABLE);
	}

	/**
	 * Neither the login nor the condition nor a fingerprint reaches the journal. Parallel requests may pass
	 * the window together and write a record each - taken without a lock on purpose.
	 */
	private static function logUnavailable(string $tableCode, string $reason): void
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
				[new Error('Row access is unavailable for a data request')],
				['source' => self::LOG_SOURCE, 'tableCode' => $tableCode, 'reason' => $reason],
			);
		}
		catch (\Throwable)
		{
			// the refusal stands without the record
		}
	}
}
