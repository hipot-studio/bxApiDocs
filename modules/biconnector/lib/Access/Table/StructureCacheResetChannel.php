<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Dictionary;
use Bitrix\BIConnector\DictionaryManager;
use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorResponse;
use Bitrix\BIConnector\Integration\Superset\SupersetInitializer;
use Bitrix\BIConnector\Superset\DomainLinkService;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;

final class StructureCacheResetChannel
{
	private const TAIL_AGENT_INTERVAL = 60;
	private const PAUSE_AFTER_SUCCESS = 60;
	private const RETRY_WINDOW = 300;
	private const RETRY_DEADLINE_AFTER_CHANGE = 10800;

	private const OPTION_REQUESTED_AT = '~structure_cache_reset_requested_at';
	private const OPTION_SENT_AT = '~structure_cache_reset_sent_at';
	private const OPTION_SUCCEEDED_AT = '~structure_cache_reset_succeeded_at';
	private const OPTION_ATTEMPTED_AT = '~structure_cache_reset_attempted_at';

	private const LOCK_KEY = 'biconnector_structure_cache_reset';

	private const UNSUPPORTED_ERROR_CODES = [
		'VERSION_NOT_SUPPORTED',
		'TABLES_CACHE_RESET_NOT_SUPPORTED',
	];

	private const DICTIONARIES = [
		Dictionary::USER_DEPARTMENT,
		Dictionary::USER_DEPARTMENT_HEAD,
		Dictionary::USER_STRUCTURE_DEPARTMENT,
		Dictionary::DEPARTMENT_PARENT_AGGREGATION,
	];

	private const DECISION_NOTHING_PENDING = 'nothing_pending';
	private const DECISION_NOTHING_TO_CLEAR = 'nothing_to_clear';
	private const DECISION_WAIT = 'wait';
	private const DECISION_SEND = 'send';
	private const DECISION_GIVE_UP = 'give_up';

	public static function recordChange(): bool
	{
		$isTransactionActive = Application::getConnection()->isTransactionActive();
		if (!$isTransactionActive && !self::hasSomethingToClear())
		{
			self::invalidateDictionaries();

			return false;
		}

		CacheResetMark::raise(self::OPTION_REQUESTED_AT, self::now());
		if ($isTransactionActive)
		{
			return true;
		}

		self::invalidateDictionaries();

		return true;
	}

	public static function deliver(bool $isEndOfRequest): void
	{
		try
		{
			$decision = self::decide(self::readCachedMarks());
			if ($decision === self::DECISION_NOTHING_PENDING || $decision === self::DECISION_WAIT)
			{
				return;
			}

			$connection = Application::getConnection();
			if (!$connection->lock(self::LOCK_KEY, 0))
			{
				return;
			}

			try
			{
				self::deliverUnderLock($isEndOfRequest);
			}
			finally
			{
				$connection->unlock(self::LOCK_KEY);
			}
		}
		catch (\Throwable $exception)
		{
			self::logSilenced($exception);
		}
	}

	public static function isPending(): bool
	{
		return self::isDeliveryPending(self::readStoredMarks());
	}

	public static function secondsUntilNextAttempt(): int
	{
		$marks = self::readStoredMarks();
		if (!self::hasFailedAttempt($marks))
		{
			return self::TAIL_AGENT_INTERVAL;
		}

		$secondsLeftInRetryWindow = (int)ceil($marks[self::OPTION_ATTEMPTED_AT] + self::RETRY_WINDOW - self::now());

		return max(self::TAIL_AGENT_INTERVAL, $secondsLeftInRetryWindow);
	}

	private static function deliverUnderLock(bool $isEndOfRequest): void
	{
		$closedAt = self::now();
		$marks = self::readStoredMarks();
		$decision = self::decide($marks);
		if ($decision === self::DECISION_NOTHING_TO_CLEAR)
		{
			self::invalidateDictionaries();
			Option::set('biconnector', self::OPTION_SENT_AT, self::formatTime($closedAt));

			return;
		}

		if ($decision === self::DECISION_GIVE_UP)
		{
			Option::set('biconnector', self::OPTION_SENT_AT, self::formatTime($closedAt));
			Logger::logErrors([new Error('Structure cache reset was given up after the retry deadline')], [
				'message' => 'Structure cache reset was not delivered',
				'requested_at' => self::formatTime($marks[self::OPTION_REQUESTED_AT]),
				'attempted_at' => self::formatTime($marks[self::OPTION_ATTEMPTED_AT]),
			]);

			return;
		}

		if ($decision !== self::DECISION_SEND)
		{
			return;
		}

		if ($isEndOfRequest && !CacheResetClientRelease::release())
		{
			return;
		}

		$startedAt = self::now();
		Option::set('biconnector', self::OPTION_ATTEMPTED_AT, self::formatTime($startedAt));

		try
		{
			self::invalidateDictionaries();
			$response = IntegratorFactory::getInstance()
				->clearTablesCache(PermissionCacheResetNotifier::STRUCTURE_TABLES)
			;
		}
		catch (\Throwable $exception)
		{
			Logger::logErrors([new Error($exception->getMessage())], [
				'message' => 'Structure cache reset was not delivered',
			]);

			return;
		}

		$unsupportedCode = self::findUnsupportedCode($response);
		if ($unsupportedCode !== null)
		{
			Option::set('biconnector', self::OPTION_SENT_AT, self::formatTime($startedAt));
			Logger::logWarning($response->getErrors(), [
				'message' => 'Structure cache reset is not supported by Superset',
				'code' => $unsupportedCode,
			]);

			return;
		}

		if (!self::isSuccessful($response))
		{
			Logger::logErrors($response->getErrors(), [
				'message' => 'Structure cache reset was not delivered',
				'status' => (string)$response->getStatus(),
			]);

			return;
		}

		$finishedAt = self::now();
		Option::set('biconnector', self::OPTION_SENT_AT, self::formatTime($startedAt));
		Option::set('biconnector', self::OPTION_SUCCEEDED_AT, self::formatTime($finishedAt));
		self::logDelivered($response);
	}

	private static function decide(array $marks): string
	{
		if ($marks[self::OPTION_REQUESTED_AT] <= $marks[self::OPTION_SENT_AT])
		{
			return self::DECISION_NOTHING_PENDING;
		}

		if (!self::hasSomethingToClear())
		{
			return self::DECISION_NOTHING_TO_CLEAR;
		}

		$now = self::now();
		$hasFailedAttempt = self::hasFailedAttempt($marks);
		if ($hasFailedAttempt && $now - $marks[self::OPTION_REQUESTED_AT] > self::RETRY_DEADLINE_AFTER_CHANGE)
		{
			return self::DECISION_GIVE_UP;
		}

		if ($now - $marks[self::OPTION_SUCCEEDED_AT] < self::PAUSE_AFTER_SUCCESS)
		{
			return self::DECISION_WAIT;
		}

		if ($hasFailedAttempt && $now - $marks[self::OPTION_ATTEMPTED_AT] < self::RETRY_WINDOW)
		{
			return self::DECISION_WAIT;
		}

		return self::DECISION_SEND;
	}

	private static function hasSomethingToClear(): bool
	{
		return
			Feature::isBuilderEnabled()
			&& SupersetInitializer::isSupersetExist()
			&& DomainLinkService::getInstance()->isLinked()
		;
	}

	private static function isSuccessful(IntegratorResponse $response): bool
	{
		$status = $response->getStatus();

		return !$response->hasErrors() && $status >= 200 && $status < 300;
	}

	private static function findUnsupportedCode(IntegratorResponse $response): ?string
	{
		foreach ($response->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			if (in_array($code, self::UNSUPPORTED_ERROR_CODES, true))
			{
				return $code;
			}
		}

		return null;
	}

	private static function hasFailedAttempt(array $marks): bool
	{
		return $marks[self::OPTION_ATTEMPTED_AT] > $marks[self::OPTION_SENT_AT];
	}

	private static function isDeliveryPending(array $marks): bool
	{
		return $marks[self::OPTION_REQUESTED_AT] > $marks[self::OPTION_SENT_AT];
	}

	private static function readCachedMarks(): array
	{
		$marks = [];
		foreach (self::markNames() as $name)
		{
			$marks[$name] = self::parseTime((string)Option::get('biconnector', $name, '0'));
		}

		return $marks;
	}

	private static function readStoredMarks(): array
	{
		return CacheResetMark::readStored(self::markNames());
	}

	private static function markNames(): array
	{
		return [
			self::OPTION_REQUESTED_AT,
			self::OPTION_SENT_AT,
			self::OPTION_SUCCEEDED_AT,
			self::OPTION_ATTEMPTED_AT,
		];
	}

	private static function invalidateDictionaries(): void
	{
		foreach (self::DICTIONARIES as $dictionaryId)
		{
			DictionaryManager::invalidateCache($dictionaryId);
		}
	}

	private static function logDelivered(IntegratorResponse $response): void
	{
		$data = $response->getData();

		Logger::logInfo('Structure cache reset delivered', [
			'answer' => is_array($data) && array_key_exists('answer', $data)
				? (string)$data['answer']
				: null,
		]);
	}

	private static function now(): float
	{
		return microtime(true);
	}

	private static function formatTime(float $time): string
	{
		return number_format($time, 4, '.', '');
	}

	private static function parseTime(string $value): float
	{
		return max(0.0, (float)$value);
	}

	private static function logSilenced(\Throwable $exception): void
	{
		try
		{
			Logger::logWarning([new Error($exception->getMessage())], [
				'message' => 'Structure cache reset notification failed',
			]);
		}
		catch (\Throwable)
		{
		}
	}
}
