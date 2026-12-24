<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\FormFeedback;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;

class FormFeedbackRateLimiter
{
	protected const MAX_REQUESTS = 10;
	protected const TIME_WINDOW = 60;
	/**
	 * Non-blocking lock attempt: a busy lock means a concurrent request of the same
	 * user is already being counted, so waiting would only hold the PHP worker and
	 * the DB connection to reach the same denial.
	 */
	protected const LOCK_TIMEOUT = 0;

	private string $cacheDir = '/aiassistant/formfeedback/ratelimit/';

	public function allow(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		// The read-filter-count-write sequence below is not atomic on its own: concurrent
		// requests would read the same state and all pass. A global named DB lock serialises
		// them per user; on DBMS without lock support the base Connection::lock() returns
		// true, keeping the previous best-effort behaviour.
		$lockName = 'aiassistant_form_feedback_rl_' . $userId;
		if (!$this->acquireLock($lockName))
		{
			// A concurrent request of the same user holds the lock - deny conservatively.
			return false;
		}

		try
		{
			$key = 'form_feedback_rate_limit_' . $userId;
			$now = time();

			$rateData = $this->getRateLimitData($key);

			$windowStart = $now - static::TIME_WINDOW;
			$rateData = array_filter($rateData, static fn($ts) => $ts > $windowStart);

			if (count($rateData) >= static::MAX_REQUESTS)
			{
				return false;
			}

			$rateData[] = $now;
			$this->setRateLimitData($key, $rateData);

			return true;
		}
		finally
		{
			$this->releaseLock($lockName);
		}
	}

	protected function acquireLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, static::LOCK_TIMEOUT);
	}

	protected function releaseLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	private function getRateLimitData(string $key): array
	{
		$cache = Cache::createInstance();
		if ($cache->initCache(static::TIME_WINDOW, $key, $this->cacheDir))
		{
			return (array)$cache->getVars();
		}

		return [];
	}

	private function setRateLimitData(string $key, array $data): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(static::TIME_WINDOW, $key, $this->cacheDir))
		{
			$cache->endDataCache($data);
		}
	}
}
