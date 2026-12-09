<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion;

use Bitrix\Main\Application;

/**
 * The named lock of the database a window of the calls of the suggestions is spent under, shared by every web
 * node: MySQL GET_LOCK, PostgreSQL bx_get_lock. A lock not given within a short while means the window is busy.
 *
 * On MySQL 5.6 a second GET_LOCK of the same session releases the first one, so nothing done under this lock
 * may take another named lock.
 */
class RateLimitLock
{
	public const TIMEOUT_SECONDS = 3;

	public function acquire(string $name): bool
	{
		return Application::getConnection()->lock($name, self::TIMEOUT_SECONDS);
	}

	public function release(string $name): void
	{
		Application::getConnection()->unlock($name);
	}
}
