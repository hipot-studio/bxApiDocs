<?php

namespace Bitrix\Call;

use Bitrix\Call\Counter\CounterRefresh;
use Bitrix\Call\Service\CallLogService;
use Bitrix\Main\Application;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserCounterTable;

/**
 * @internal
 */
class Counter
{
	const CACHE_TTL = 86400; // 1 day
	const CACHE_NAME = 'call_counter_v1';
	const CACHE_PATH = '/bx/call/counter/';

	const TYPE_CALLLOG = 'list';
	const MODULE_ID = 'call';

	// App menu badge reads b_user_counter['call_list']; the pull:onGetMobileCounter surface keeps its own
	// TYPE_CALLLOG ('list') identifier. Two ids for the same missed-calls entity — do not unify them.
	const USER_COUNTER_CODE = 'call_list';

	/**
	 * Seconds a recount waits for the per-user lock of the badge; not a constant so that tests can skip the wait.
	 */
	private static int $lockWaitSec = 1;

	/**
	 * Code of the unseen missed calls counter in the portal-wide counter storage.
	 *
	 * Named apart from the mobile type above: that one belongs to another mechanism with another client.
	 */
	public const PORTAL_COUNTER_CODE = 'call_unseen';

	/**
	 * Get count of missed calls for a specific user
	 *
	 * Answered from the cache when it is warm: a publication of the number leaves it there under the lock of the
	 * badge (@see self::refresh()), and a miss is counted here and cached.
	 *
	 * @param int $userId
	 * @return int
	 */
	public static function getCount(int $userId): int
	{
		if ($userId <= 0)
		{
			return 0;
		}

		$cache = \Bitrix\Main\Data\Cache::createInstance();
		if ($cache->initCache(self::CACHE_TTL, self::CACHE_NAME . '_' . $userId, self::CACHE_PATH))
		{
			return (int)$cache->getVars();
		}

		// The mobile badge and the journal must count the same thing. Counting rows by USER_ID here would
		// keep showing a guest the missed calls of a chat they were removed from - and those rows are the
		// ones the journal deliberately never clears, so the badge would stay lit with nothing able to put
		// it out. The cut lives in one place: CallLogService.
		$count = (new CallLogService())->getMissedCounter($userId);

		$cache->startDataCache();
		$cache->endDataCache($count);

		return $count;
	}

	/**
	 * Put an already counted number into the counter cache of a user
	 *
	 * Nothing is counted here - the caller brings the number. A warm cache is rewritten rather than left
	 * alone: startDataCache() writes nothing on a hit, and a warm-up that only wrote on a miss would silently
	 * keep the previous number.
	 *
	 * @param int $userId
	 * @param int $value
	 * @return void
	 */
	public static function warmCache(int $userId, int $value): void
	{
		if ($userId <= 0)
		{
			return;
		}

		$cache = \Bitrix\Main\Data\Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::CACHE_TTL, self::CACHE_NAME . '_' . $userId, self::CACHE_PATH))
		{
			$cache->endDataCache($value);
		}
	}

	/**
	 * Clear cache for a specific user or all users
	 *
	 * @param int|null $userId
	 * @return bool
	 */
	public static function clearCache($userId = null): bool
	{
		$cache = \Bitrix\Main\Data\Cache::createInstance();
		if ($userId)
		{
			$cache->clean(self::CACHE_NAME . '_' . $userId, self::CACHE_PATH);
		}
		else
		{
			$cache->cleanDir(self::CACHE_PATH);
		}

		return true;
	}

	/**
	 * Store the number of unseen missed calls in the portal-wide counter
	 *
	 * The value is absolute rather than an increment: the journal recount is the source of truth.
	 * The platform suppresses only the row update and the pull event of an unchanged value: the managed
	 * cache of all portal counters of the user is dropped on every call, so deciding whether the write is
	 * worth it is up to the caller.
	 *
	 * @param int $userId
	 * @param int $value
	 * @return void
	 */
	public static function writePortalValue(int $userId, int $value): void
	{
		if ($userId <= 0)
		{
			return;
		}

		// ALL_SITES is the only marker the publication may write under: it runs from call events and
		// agents, where SITE_ID is undefined, and a value stored per site would be invisible elsewhere.
		\CUserCounter::Set($userId, self::PORTAL_COUNTER_CODE, $value, \CUserCounter::ALL_SITES);
	}

	/**
	 * Read the number of unseen missed calls back from the portal-wide counter
	 *
	 * The pair with writePortalValue() has to stay symmetric - same code, same site marker - or the
	 * two halves would address different rows. Zero is returned while the user has no row yet.
	 *
	 * @param int $userId
	 * @return int
	 */
	public static function readPortalValue(int $userId): int
	{
		if ($userId <= 0)
		{
			return 0;
		}

		return (int)\CUserCounter::GetValue($userId, self::PORTAL_COUNTER_CODE, \CUserCounter::ALL_SITES);
	}

	/**
	 * Recompute the missed-calls value the way the journal counts it - a guest only within the chats
	 * they are still in - and persist it to b_user_counter: the app menu badge always, the portal counter
	 * of the menu item only when its row holds another number, as refresh() does. CUserCounter::Set also
	 * broadcasts the standard user_counter pull. The recount and the writes share a per-user lock,
	 * so concurrent updates cannot overwrite a fresher absolute value with a stale one.
	 *
	 * @param int $userId
	 * @return int|null Recomputed value, or null if the per-user lock could not be taken; the badge then self-heals on the next counter change.
	 */
	public static function resync(int $userId): ?int
	{
		if ($userId <= 0)
		{
			return 0;
		}

		return self::recountUnderLock($userId, static function (int $count) use ($userId): int {
			\CUserCounter::Set($userId, self::USER_COUNTER_CODE, $count, '**');
			self::writePortalValueIfChanged($userId, $count);
			self::clearCache($userId);

			return $count;
		});
	}

	/**
	 * Recount the value the way resync() does and store it before the per-user lock is released: the badge and the
	 * portal counter of the menu item each only when its row holds another number - writing either drops the
	 * managed cache of every counter of the user - and the counter cache with the recount either way.
	 *
	 * @param int $userId
	 * @return CounterRefresh The recount and whether the badge was rewritten; while the per-user lock is held by
	 *     another process nothing is counted or stored, and only isLockBusy may be read.
	 */
	public static function refresh(int $userId): CounterRefresh
	{
		if ($userId <= 0)
		{
			return CounterRefresh::counted(0, false);
		}

		$refresh = self::recountUnderLock($userId, static function (int $count) use ($userId): CounterRefresh {
			$isChanged = $count !== self::readBadge($userId);
			if ($isChanged)
			{
				\CUserCounter::Set($userId, self::USER_COUNTER_CODE, $count, '**');
			}
			// The menu item of the section reads a code of its own; written under the same lock, so that the
			// two codes cannot part, and only when it holds another number, for the same managed cache.
			self::writePortalValueIfChanged($userId, $count);
			self::warmCache($userId, $count);

			return CounterRefresh::counted($count, $isChanged);
		});

		return $refresh ?? CounterRefresh::lockBusy();
	}

	/**
	 * The number the app menu badge holds, under the code and the site marker resync() writes it with.
	 *
	 * Read off b_user_counter rather than through CUserCounter: that one remembers the values it has read for
	 * the rest of the process, so a number another process wrote since would not be seen. Zero while the user
	 * has no row yet.
	 *
	 * @param int $userId
	 * @return int
	 */
	public static function readBadge(int $userId): int
	{
		if ($userId <= 0)
		{
			return 0;
		}

		$row = UserCounterTable::getByPrimary(
			['USER_ID' => $userId, 'SITE_ID' => '**', 'CODE' => self::USER_COUNTER_CODE],
			['select' => ['CNT']],
		)->fetch();

		return is_array($row) ? (int)$row['CNT'] : 0;
	}

	/**
	 * The number the menu item of the section holds, read off its row for the reason readBadge() gives.
	 *
	 * @param int $userId
	 * @return int
	 */
	private static function readPortalRow(int $userId): int
	{
		$row = UserCounterTable::getByPrimary(
			['USER_ID' => $userId, 'SITE_ID' => \CUserCounter::ALL_SITES, 'CODE' => self::PORTAL_COUNTER_CODE],
			['select' => ['CNT']],
		)->fetch();

		return is_array($row) ? (int)$row['CNT'] : 0;
	}

	/**
	 * Store the recount in the portal counter of the menu item unless its row already holds it: every write drops
	 * the managed cache of all portal counters of the user (@see self::writePortalValue()).
	 *
	 * @param int $userId
	 * @param int $count
	 * @return void
	 */
	private static function writePortalValueIfChanged(int $userId, int $count): void
	{
		if ($count !== self::readPortalRow($userId))
		{
			self::writePortalValue($userId, $count);
		}
	}

	/**
	 * Hand $store the value recounted under the per-user lock of the badge, with both pinned to master.
	 *
	 * @param int $userId
	 * @param callable(int): mixed $store
	 * @return mixed What $store returned, or null if the lock is held by another process.
	 */
	private static function recountUnderLock(int $userId, callable $store): mixed
	{
		$connection = Application::getConnection();
		$lockName = 'call_counter_' . $userId;
		if (!$connection->lock($lockName, self::$lockWaitSec))
		{
			// Another recompute for this user is in flight, and it may have counted before the change that brought
			// the caller here. Nothing is stored; who stores the number later is up to the caller.
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		try
		{
			// Pin the recount and the write to master: after a cluster delete a lagging replica may still
			// return the removed rows, and the badge is read before it is written.
			$pool->useMasterOnly(true);

			// A fresh service on purpose: it keeps guest flags and chat membership for its lifetime, and the
			// membership must be read here, under the lock, rather than taken from whoever asked for the recount.
			$count = (new CallLogService())->getMissedCounter($userId);

			return $store($count);
		}
		finally
		{
			// Release the advisory lock while still pinned to master: on a PG cluster release_lock is a
			// plain SELECT and would be routed to a replica that never held it, leaving the lock stuck.
			try
			{
				$connection->unlock($lockName);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
	}

	/**
	 * Handler for mobile counter types registration
	 *
	 * @param \Bitrix\Main\Event $event
	 * @return EventResult
	 */
	public static function onGetMobileCounterTypes(\Bitrix\Main\Event $event): EventResult
	{
		return new EventResult(
			EventResult::SUCCESS,
			[
				self::TYPE_CALLLOG => [
					'NAME' => Loc::getMessage('CALL_COUNTER_TYPE_CALLLOG'),
					'DEFAULT' => true
				],
			],
			self::MODULE_ID
		);
	}

	/**
	 * Handler for mobile counter value
	 *
	 * @param \Bitrix\Main\Event $event
	 * @return EventResult
	 */
	public static function onGetMobileCounter(\Bitrix\Main\Event $event): EventResult
	{
		$params = $event->getParameters();
		$userId = (int)($params['USER_ID']);

		$counter = self::getCount($userId);

		$mobileCounters = [
			[
				'TYPE' => self::TYPE_CALLLOG,
				'COUNTER' => $counter,
			],
		];

		return new EventResult(EventResult::SUCCESS, $mobileCounters, self::MODULE_ID);
	}
}
