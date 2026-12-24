<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\Rls\RlsAccess;
use Bitrix\BIConnector\Access\Rls\RlsAccessContext;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Repository\SupersetUserRepository;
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

	/** Reasons of a ROW_RULES_REQUIRED refusal, as journaled. */
	public const REQUIRED_NO_LOGIN = 'no_login';
	public const REQUIRED_BAD_SIGNATURE = 'bad_signature';
	public const REQUIRED_BAD_SHAPE = 'bad_shape';
	public const REQUIRED_USER_NOT_FOUND = 'user_not_found';
	public const REQUIRED_NOT_CAPABLE = 'not_capable';

	private SupersetUserRepository $users;

	/** @var \Closure(int, string): RlsAccess */
	private \Closure $rlsAccess;

	/**
	 * @param SupersetUserRepository|null $users
	 * @param \Closure|null $rlsAccess fn(int $userId, string $tableCode): RlsAccess
	 */
	public function __construct(
		?SupersetUserRepository $users = null,
		?\Closure $rlsAccess = null,
	)
	{
		$this->users = $users ?? new SupersetUserRepository();
		$this->rlsAccess = $rlsAccess
			?? static fn(int $userId, string $tableCode): RlsAccess =>
				(new AccessController($userId))->getRlsAccess([$tableCode])[$tableCode]
		;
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

	/**
	 * A request without a viewer the portal can vouch for is refused whatever the table: the rules and links that
	 * restrict a table change without the client knowing, and nobody proves whose rows such a request reads.
	 */
	private function evaluate(
		string $tableCode,
		?string $login,
		?string $loginSign,
		string $key,
		RlsProtocolRequest $request,
	): RlsAccessDecision
	{
		if ($login === null)
		{
			return self::refuseRequired($tableCode, self::REQUIRED_NO_LOGIN);
		}

		if (!LoginSignature::isValid($key, $login, $loginSign))
		{
			return self::refuseRequired($tableCode, self::REQUIRED_BAD_SIGNATURE);
		}

		if ($login === self::SERVICE_LOGIN)
		{
			return $this->decide($tableCode, RlsAccess::unrestricted(), $request);
		}

		if (!preg_match(self::LOGIN_PATTERN, $login))
		{
			return self::refuseRequired($tableCode, self::REQUIRED_BAD_SHAPE);
		}

		$userId = $this->users->getExistingUserIdByLogin($login);
		if ($userId === null)
		{
			return self::refuseRequired($tableCode, self::REQUIRED_USER_NOT_FOUND);
		}

		return $this->decide($tableCode, ($this->rlsAccess)($userId, $tableCode), $request);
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
					return self::refuseRequired($tableCode, self::REQUIRED_NOT_CAPABLE);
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

	private static function refuseRequired(string $tableCode, string $reason): RlsAccessDecision
	{
		self::log($tableCode, $reason, RlsAccessDecision::ERROR_REQUIRED, 'Row rules are required for a data request');

		return RlsAccessDecision::refuse(RlsAccessDecision::ERROR_REQUIRED);
	}

	private static function logUnavailable(string $tableCode, string $reason): void
	{
		self::log(
			$tableCode,
			$reason,
			RlsAccessDecision::ERROR_UNAVAILABLE,
			'Row access is unavailable for a data request',
		);
	}

	/**
	 * Neither the login, its signature, the condition nor a fingerprint reaches the journal. Parallel requests may
	 * pass the window together and write a record each - taken without a lock on purpose.
	 */
	private static function log(string $tableCode, string $reason, string $error, string $message): void
	{
		try
		{
			$cache = Cache::createInstance();
			$markId = md5($error . '|' . $tableCode . '|' . $reason);
			if ($cache->initCache(self::LOG_INTERVAL, $markId, self::LOG_MARK_DIR))
			{
				return;
			}
			$cache->startDataCache();
			$cache->endDataCache(['loggedAt' => time()]);

			Logger::logWarning(
				[new Error($message)],
				['source' => self::LOG_SOURCE, 'tableCode' => $tableCode, 'error' => $error, 'reason' => $reason],
			);
		}
		catch (\Throwable)
		{
			// the refusal stands without the record
		}
	}
}
