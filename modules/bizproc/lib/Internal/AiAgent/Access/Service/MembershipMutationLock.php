<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\Service;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\IdentityLockConnectionFactory;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\Result;

final class MembershipMutationLock
{
	private static array $held = [];
	private static ?MysqliConnection $sharedConnection = null;
	private static bool $useGlobalLock = false;

	public static function runMany(array $templateIds, callable $operation): Result
	{
		$templateIds = array_values(array_unique(array_filter(array_map('intval', $templateIds))));
		sort($templateIds, SORT_NUMERIC);

		return self::runSorted($templateIds, $operation);
	}

	public static function runManyOrFail(array $templateIds, callable $operation): mixed
	{
		$value = null;
		$result = self::runMany($templateIds, static function () use ($operation, &$value): Result {
			$value = $operation();

			return new Result();
		});
		if (!$result->isSuccess())
		{
			throw new \RuntimeException('Unable to lock agent membership');
		}

		return $value;
	}

	private static function runSorted(array $templateIds, callable $operation): Result
	{
		if ($templateIds === [] || (self::$useGlobalLock && self::$held !== []))
		{
			return $operation();
		}

		$templateId = array_shift($templateIds);

		return self::run($templateId, static fn (): Result => self::runSorted($templateIds, $operation));
	}

	public static function run(int $templateId, callable $operation, ?bool &$cleanupFailed = null): Result
	{
		$cleanupFailed = false;
		if ($templateId <= 0 || isset(self::$held[$templateId]) || (self::$useGlobalLock && self::$held !== []))
		{
			return $operation();
		}

		$connection = Application::getConnection();
		$owned = false;
		$locked = false;
		$name = 'bizproc_ai_agent_membership_' . $templateId;
		try
		{
			try
			{
				if ($connection instanceof MysqliConnection)
				{
					if (self::$sharedConnection !== null)
					{
						$connection = self::$sharedConnection;
					}
					else
					{
						$primary = $connection;
						$connection = (new IdentityLockConnectionFactory())->create($primary);
						$owned = $connection !== $primary;
						if (self::$held === [])
						{
							self::$useGlobalLock = !self::canHoldMultipleLocks($connection);
							self::$sharedConnection = $connection;
						}
					}
					if (self::$useGlobalLock)
					{
						// MySQL 5.6 releases the previous named lock when acquiring another.
						$name = 'bizproc_ai_agent_membership';
					}
				}
				$locked = $connection->lock($name, AudienceSyncService::LOCK_TIMEOUT_SECONDS);
			}
			catch (\Throwable)
			{
				$locked = false;
			}

			if (!$locked)
			{
				return (new Result())->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
			}

			self::$held[$templateId] = true;
			try
			{
				return $operation();
			}
			finally
			{
				unset(self::$held[$templateId]);
				try
				{
					if ($connection->unlock($name) === false)
					{
						$cleanupFailed = true;
					}
				}
				catch (\Throwable)
				{
					$cleanupFailed = true;
				}
			}
		}
		finally
		{
			if ($owned)
			{
				if (self::$sharedConnection === $connection)
				{
					self::$sharedConnection = null;
					self::$useGlobalLock = false;
				}
				try
				{
					$connection->disconnect();
				}
				catch (\Throwable)
				{
					$cleanupFailed = $cleanupFailed || $locked;
				}
			}
		}
	}

	private static function canHoldMultipleLocks(MysqliConnection $connection): bool
	{
		$name = 'bizproc_ai_agent_lock_probe_' . bin2hex(random_bytes(16));
		$firstLocked = false;
		$secondLocked = false;
		try
		{
			$firstLocked = $connection->lock($name . '_a', 0);
			if ($firstLocked)
			{
				$secondLocked = $connection->lock($name . '_b', 0);
			}
		}
		finally
		{
			try
			{
				$firstReleased = $connection->unlock($name . '_a');
			}
			finally
			{
				$secondReleased = $connection->unlock($name . '_b');
			}
		}

		return $firstLocked && $secondLocked && $firstReleased && $secondReleased;
	}
}
