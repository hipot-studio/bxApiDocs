<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Vibecodeconnector\Infrastructure\Agent\AiLimitsSwitchDeliveryAgent;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

final class AiLimitsSwitchService
{
	private const MODULE_ID = 'vibecodeconnector';
	private const LEGACY_VERSION_PREFIX = 'ai_limits_switch_';
	private const VERSION_PREFIX = 'ai_limits_switch_current_';
	private const FAILURE_PREFIX = 'ai_limits_switch_failure_';
	private const PERSONAL_BACKFILL = 'ai_limits_switch_backfill_personal';
	private const MAX_VERSION = 9_007_199_254_740_991;
	// Leaves room for local offsets within MySQL's four-digit year range.
	private const MAX_WAKE_TIMESTAMP = 253_402_128_000;
	private const RETRY_DELAYS = [1 => 300, 2 => 1800, 3 => 10800];
	private const PERMANENT_ERRORS = [
		'ACCESS_DENIED',
		'AI_LIMITS_BAD_PARAMS',
		'BAD_PARAMS',
		'FEATURE_DISABLED',
		'NOT_REGISTERED',
		'PORTAL_SUSPENDED',
	];

	public function __construct(
		private ?AiLimitsClient $client = null,
		private readonly AiLimitsCache $cache = new AiLimitsCache(),
	)
	{
	}

	public function setCompany(bool $on): void
	{
		$this->send('company', $on);
	}

	public function setPersonal(bool $on): void
	{
		$this->send('personal', $on);
	}

	public function backfillPersonal(): void
	{
		$outcome = Option::get(self::MODULE_ID, self::PERSONAL_BACKFILL, '', '');
		if ($outcome !== '' && !is_numeric($outcome))
		{
			return;
		}

		if (self::readCurrentVersion('personal') !== null || !AiLimitsAvailability::isEnabled('personal', actorId: 0))
		{
			Option::set(self::MODULE_ID, self::PERSONAL_BACKFILL, 'skipped');

			return;
		}

		$legacyVersion = Option::getRealValue(self::MODULE_ID, self::LEGACY_VERSION_PREFIX . 'personal', '');
		$version = self::parseVersion($legacyVersion);
		if ($version === null)
		{
			$reason = $legacyVersion === null ? 'NO_LEGACY_VERSION' : 'INVALID_LEGACY_VERSION';
			Option::set(self::MODULE_ID, self::PERSONAL_BACKFILL, $reason);

			return;
		}

		$nextName = AiLimitsSwitchDeliveryAgent::name('personal', true, $version, 2);
		$nextAt = null;
		if ($outcome !== '')
		{
			$nextAt = (int)$outcome;
		}
		elseif (!AiLimitsSwitchDeliveryAgent::isRegistered($nextName))
		{
			$nextAt = $this->deliver('personal', true, $version, 1);
		}

		if ($nextAt === null)
		{
			Option::set(self::MODULE_ID, self::PERSONAL_BACKFILL, 'processed');
		}
		else
		{
			self::scheduleAgentRetry('personal', true, $version, 2, $nextAt);
		}
	}

	public function retry(string $scope, bool $on, int $version, int $attempt, ?int $legacyNotBefore = null): void
	{
		$name = AiLimitsSwitchDeliveryAgent::name($scope, $on, $version, $attempt, $legacyNotBefore);
		if (
			self::lastVersion($scope) !== $version
			|| AiLimitsAvailability::isEnabled($scope, actorId: 0) !== $on
			|| !AiLimitsSwitchDeliveryAgent::isRegistered($name)
		)
		{
			return;
		}

		$nextName = AiLimitsSwitchDeliveryAgent::name($scope, $on, $version, $attempt + 1);
		if (AiLimitsSwitchDeliveryAgent::isRegistered($nextName))
		{
			AiLimitsSwitchDeliveryAgent::cancel($name);

			return;
		}

		if ($legacyNotBefore !== null)
		{
			self::scheduleAgentRetry($scope, $on, $version, $attempt, $legacyNotBefore, $name);

			return;
		}

		$nextAt = $this->deliver($scope, $on, $version, $attempt);
		if ($nextAt !== null)
		{
			self::scheduleAgentRetry($scope, $on, $version, $attempt + 1, $nextAt, $name);
		}
	}

	private function send(string $scope, bool $on): void
	{
		$previous = self::lastVersion($scope);
		$version = max((int)(microtime(true) * 1000), ($previous ?? 0) + 1);
		if ($version > self::MAX_VERSION)
		{
			throw new SystemException('AI limits switch version is exhausted');
		}

		Option::set(self::MODULE_ID, self::VERSION_PREFIX . $scope, (string)$version);
		if ($previous !== null)
		{
			AiLimitsSwitchDeliveryAgent::cancelVersion($scope, $previous);
		}

		$nextAt = $this->deliver($scope, $on, $version, 1, synchronous: true);
		if ($nextAt !== null)
		{
			$name = AiLimitsSwitchDeliveryAgent::schedule($scope, $on, $version, 2, $nextAt);
			if (self::lastVersion($scope) !== $version)
			{
				AiLimitsSwitchDeliveryAgent::cancel($name);
			}
		}
	}

	private function deliver(string $scope, bool $on, int $version, int $attempt, bool $synchronous = false): ?int
	{
		[$reason, $retryable, $retryAfter] = $this->dispatch($scope, $on, $version);
		if (self::lastVersion($scope) !== $version)
		{
			return null;
		}

		if ($reason === null)
		{
			$this->cache->invalidatePortal();

			return null;
		}

		$nextAt = $this->nextAttemptAt($attempt, $retryable, $retryAfter);
		if ($nextAt !== null)
		{
			return $nextAt;
		}

		Option::set(self::MODULE_ID, self::FAILURE_PREFIX . $scope . '_' . $version, $reason, '');
		if ($synchronous)
		{
			throw new SystemException($reason === 'PROTOCOL_ERROR'
				? 'Invalid AI limits switch response: PROTOCOL_ERROR'
				: 'AI limits switch was not confirmed: ' . $reason
			);
		}

		return null;
	}

	private static function lastVersion(string $scope): ?int
	{
		return self::readCurrentVersion($scope)
			?? self::parseVersion(Option::getRealValue(self::MODULE_ID, self::LEGACY_VERSION_PREFIX . $scope, ''))
		;
	}

	private static function readCurrentVersion(string $scope): ?int
	{
		return self::parseVersion(Option::getRealValue(self::MODULE_ID, self::VERSION_PREFIX . $scope, ''));
	}

	private static function parseVersion(?string $value): ?int
	{
		if ($value === null || !preg_match('/\A[1-9][0-9]{0,15}\z/', $value))
		{
			return null;
		}

		$version = (int)$value;

		return $version <= self::MAX_VERSION ? $version : null;
	}

	private static function scheduleAgentRetry(
		string $scope,
		bool $on,
		int $version,
		int $nextAttempt,
		int $nextAt,
		?string $current = null,
	): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			AiLimitsSwitchDeliveryAgent::schedule($scope, $on, $version, $nextAttempt, $nextAt);
			if ($current === null)
			{
				Option::set(self::MODULE_ID, self::PERSONAL_BACKFILL, 'processed');
				$current = AiLimitsSwitchDeliveryAgent::class . '::backfillPersonal();';
			}

			AiLimitsSwitchDeliveryAgent::cancel($current);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function nextAttemptAt(int $attempt, bool $retryable, int $retryAfter): ?int
	{
		$delay = $retryable ? (self::RETRY_DELAYS[$attempt] ?? null) : null;
		if ($delay === null)
		{
			return null;
		}

		$now = time();

		return $now + min(max($delay, $retryAfter), self::MAX_WAKE_TIMESTAMP - $now);
	}

	/** @return array{?string, bool, int} */
	private function dispatch(string $scope, bool $on, int $version): array
	{
		$memberId = (new PortalMemberId())->get();
		if ($memberId === null)
		{
			return ['NO_MEMBER_ID', false, 0];
		}

		$this->client ??= new AiLimitsClient((new BaseEndpointProvider())->getBaseUrl());
		try
		{
			$result = $this->client->setSwitch($memberId, $scope, $on, $version);
		}
		catch (DB\Exception $exception)
		{
			throw $exception;
		}
		catch (\Exception)
		{
			return ['TRANSPORT_ERROR', true, 0];
		}

		if (!$result->isSuccess())
		{
			return $this->classifyErrors($result);
		}

		if ($this->client->getLastHttpStatus() === 0)
		{
			return ['TRANSPORT_ERROR', true, 0];
		}

		$part = $result->getData()[$scope] ?? null;
		$outcome = is_array($part) ? ($part['outcome'] ?? null) : null;
		if (in_array($outcome, ['OLDER', 'CONFLICT'], true))
		{
			return ['AI_LIMITS_SWITCH_' . $outcome, false, 0];
		}

		if (
			!in_array($outcome, ['APPLIED', 'DUPLICATE'], true)
			|| ($part['on'] ?? null) !== $on
			|| ($part['version'] ?? null) !== $version
		)
		{
			return ['PROTOCOL_ERROR', false, 0];
		}

		return [null, false, 0];
	}

	/** @return array{string, bool, int} */
	private function classifyErrors(Result $result): array
	{
		$reason = null;
		$retryAfter = 0;
		foreach ($result->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			if (in_array($code, self::PERMANENT_ERRORS, true))
			{
				return [$code, false, 0];
			}

			$reason ??= $code;
			if ($code === 'RATE_LIMITED')
			{
				$delay = $error->getCustomData()['retryAfterSeconds'] ?? null;
				if (is_int($delay) && $delay > 0)
				{
					$retryAfter = max($retryAfter, $delay);
				}
			}
		}

		$httpStatus = $this->client->getLastHttpStatus();
		if (in_array($httpStatus, [401, 403], true))
		{
			return [$reason ?? 'ACCESS_DENIED', false, 0];
		}

		return [$reason ?? 'TRANSPORT_ERROR', true, $retryAfter];
	}
}
