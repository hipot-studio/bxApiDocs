<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\ResourceType;

use Bitrix\Booking\Internals\Exception\ResourceType\ResourceTypeLockException;
use Bitrix\Main\Application;

/**
 * Serialises every write of a resource type, so that two portals users can not take the same name
 * at once. The lock is a GET_LOCK held by the connection, not by the transaction: it has to be
 * taken before the transaction opens and released in a finally after the transaction has ended,
 * because a rollback leaves it untouched.
 */
class ResourceTypeLock
{
	private const LOCK_NAME = 'booking.resourcetypelock';
	private const LOCK_TIMEOUT = 5;

	public function acquire(): void
	{
		if (!Application::getConnection()->lock(self::LOCK_NAME, self::LOCK_TIMEOUT))
		{
			throw new ResourceTypeLockException();
		}
	}

	public function release(): void
	{
		Application::getConnection()->unlock(self::LOCK_NAME);
	}
}
