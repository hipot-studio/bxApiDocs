<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Services\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\Date;
use Bitrix\Main\UserCounterTable;
use Bitrix\Main\UserTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveriesMenuCounterRecount;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryCountsCache;
use Bitrix\StaffTrack\Public\Provider\Delivery\DeliveriesAvailabilityProvider;

/**
 * The sum of the three step counts at the «Deliveries» menu item, from the totals kept for the portal
 * ({@see DeliveryCountsCache}). The number depends on the day of
 * the user: the steps look back a week from today, so the recipients are counted by their own today. The agent
 * ({@see \Bitrix\StaffTrack\Infrastructure\Agent\Delivery\DeliveriesMenuCounterAgent}) recounts the days where
 * the day changes without any change of the deliveries.
 *
 * The menu is cached, so its item holds only the code, and the menu reads the number from the counters of the user and
 * follows their pull. The number is written to each recipient, only where it differs: every write drops the cache of
 * the counters of the user. The recipients are the users who opened the section, whose rows of the code are there:
 * the opening writes the number even when it is zero, since the menu reads zero for a user without a row as well.
 * A recipient who lost the section loses the row, and the next opening makes the user a recipient again.
 *
 * A change of the deliveries only requests a pass ({@see DeliveriesMenuCounterRecount}): the changes in its window
 * make one pass, which writes the number to the recipients the pull of the counters reaches, the active ones, and
 * checks no access. The inactive recipients, the access and the rows of those who lost it are left to the agent.
 *
 * The count and its writes go under a named lock of the database, so a count made earlier never writes its number
 * over the one of a later count. Nobody waits for the lock. MySQL 5.6 keeps one named lock per session: the lock is
 * taken where the session holds no other one, in the agents or on the opening of the section.
 */
class DeliveriesMenuCounter
{
	public const CODE = 'stafftrack_deliveries_unassigned';

	private const MODULE_ID = 'stafftrack';
	private const LOCK_NAME = 'stafftrack.deliveries.menu_counter';
	private const OPENING_LOCK_TIMEOUT = 0;
	private const AGENT_LOCK_TIMEOUT = 0;
	private const USER_BATCH = 500;
	// The window of the activity within which the pull of the counters of the main module reaches a user,
	// see CUserCounter::SendPullEvent(); the main module has no constant of it
	private const PULL_ACTIVITY_WINDOW = 3600;

	/**
	 * Writes the number to the user who opens the section, which makes the user a recipient of its changes. Without
	 * the lock the number is only shown: the next opening writes it.
	 */
	public function showTo(int $userId): int
	{
		if (!$this->lock(self::OPENING_LOCK_TIMEOUT))
		{
			$this->log('the number is not written to user ' . $userId . ': the lock is held');

			return $this->value($userId);
		}

		try
		{
			$value = $this->value($userId);
			if ($this->storedValue($userId) !== $value)
			{
				$this->write($userId, $value);
			}

			return $value;
		}
		finally
		{
			$this->unlock();
		}
	}

	/**
	 * The number for the user, without making the user a recipient.
	 */
	public function value(int $userId): int
	{
		return array_sum($this->countsCache()->totals($this->today($userId)));
	}

	/**
	 * After a change of the deliveries: the totals kept before the change are dropped, the new totals of today of the
	 * current user are kept, so the pages of the section reading them after its pull take them from the cache, and a
	 * pass is requested. The request goes after the totals are kept: a count that read them before another change was
	 * committed may keep them after the pass of that change, and the pass requested here, taken only after them, drops
	 * them. A failure of the count does not lose the request. Neither the lock nor the recipients are touched.
	 */
	public function requestRefresh(): void
	{
		$countsCache = $this->countsCache();
		$countsCache->clean();
		try
		{
			$countsCache->refreshTotals($this->today($this->currentUserId()));
		}
		finally
		{
			$this->recount()->request();
		}
	}

	/**
	 * The pass requested by the changes: writes the number counted anew to the active recipients where it differs,
	 * without checking their access. The request is taken under the lock before anything is read, so a change made
	 * during the pass requests another one. Then the kept totals are dropped: a count started before a change was
	 * committed may have kept the old ones after the change cleaned them, and the days without an active recipient
	 * are counted anew on reading. Without the lock nothing is done and the request stays.
	 *
	 * @return bool false when the lock is held and the pass is to be tried again
	 */
	public function refreshActive(): bool
	{
		if (!$this->lock(self::AGENT_LOCK_TIMEOUT))
		{
			$this->log('the number is not counted anew: the lock is held');

			return false;
		}

		try
		{
			$this->recount()->take();
			$this->countsCache()->clean();
			$recipients = $this->recipients();
			if ($recipients === [])
			{
				return true;
			}

			$active = $this->activeOf(array_keys($recipients));
			$todays = $this->todaysOf($active);
			$values = [];
			foreach ($active as $userId)
			{
				$today = $todays[$userId];
				$day = $today->format('Y-m-d');
				// One count per day, however many recipients are in it
				$values[$day] ??= array_sum($this->countsCache()->refreshTotals($today));
				if ($recipients[$userId] !== $values[$day])
				{
					$this->write($userId, $values[$day]);
				}
			}
		}
		finally
		{
			$this->unlock();
		}

		return true;
	}

	/**
	 * Writes the numbers of the days the recipients are in, taken from the totals kept for the portal, only where they
	 * differ from the written ones. For the agent that follows the change of the day: the kept totals are not dropped,
	 * and a held lock skips the run, since the next one comes soon.
	 */
	public function refreshDays(): void
	{
		if (!$this->lock(self::AGENT_LOCK_TIMEOUT))
		{
			$this->log('the days are not counted anew: the lock is held');

			return;
		}

		try
		{
			$this->refreshHeld();
		}
		finally
		{
			$this->unlock();
		}
	}

	protected function countsCache(): DeliveryCountsCache
	{
		return new DeliveryCountsCache();
	}

	protected function recount(): DeliveriesMenuCounterRecount
	{
		return new DeliveriesMenuCounterRecount();
	}

	/**
	 * The users the pull of the counters of the main module reaches: the users of the portal, not the external ones,
	 * active within its window by the clock of the database, as {@see \CUserCounter::SendPullEvent()} takes them.
	 * A deactivated user is left out as well, though the pull would reach him.
	 *
	 * @param list<int> $userIds
	 * @return list<int> the active ones, in the order given
	 */
	protected function activeOf(array $userIds): array
	{
		$helper = Application::getConnection()->getSqlHelper();
		$activeIds = [];
		foreach (array_chunk($userIds, self::USER_BATCH) as $batch)
		{
			$rows = UserTable::query()
				->setSelect(['ID'])
				->registerRuntimeField(new ExpressionField(
					'IS_ACTIVE_FOR_PULL',
					'CASE WHEN %s > ' . $helper->addSecondsToDateTime(-self::PULL_ACTIVITY_WINDOW)
						. ' THEN 1 ELSE 0 END',
					'LAST_ACTIVITY_DATE',
				))
				->whereIn('ID', $batch)
				->where('ACTIVE', true)
				->where('IS_REAL_USER', true)
				->where('IS_ACTIVE_FOR_PULL', 1)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$activeIds[(int)$row['ID']] = true;
			}
		}

		return array_values(array_filter($userIds, static fn (int $userId): bool => isset($activeIds[$userId])));
	}

	/**
	 * Today in the time zone of the user. The offset is forced: the agent runs with the time zones switched off.
	 */
	protected function today(int $userId): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($userId, true));
	}

	/**
	 * Today of each user as {@see self::today()} takes it. The core reads the record of every user but the current one
	 * on its own, so the zones of the others are read here by batches.
	 *
	 * @param list<int> $userIds
	 * @return array<int, Date> user id => today
	 */
	protected function todaysOf(array $userIds): array
	{
		$now = time();
		$offsets = $this->offsetsOf($userIds);
		$todays = [];
		foreach ($userIds as $userId)
		{
			$todays[$userId] = isset($offsets[$userId])
				? Date::createFromTimestamp($now + $offsets[$userId])
				: $this->today($userId)
			;
		}

		return $todays;
	}

	protected function availability(): DeliveriesAvailabilityProvider
	{
		return new DeliveriesAvailabilityProvider();
	}

	/**
	 * @return array<int, int> user id => the number written to the user
	 */
	protected function recipients(): array
	{
		$rows = UserCounterTable::query()
			->setSelect(['USER_ID', 'CNT'])
			->where('CODE', self::CODE)
			->where('SITE_ID', \CUserCounter::ALL_SITES)
			->fetchAll()
		;

		$recipients = [];
		foreach ($rows as $row)
		{
			$recipients[(int)$row['USER_ID']] = (int)$row['CNT'];
		}

		return $recipients;
	}

	protected function write(int $userId, int $value): void
	{
		\CUserCounter::Set($userId, self::CODE, $value, \CUserCounter::ALL_SITES);
	}

	/**
	 * The counters of the main module delete the rows of a code only for all the users at once: the zero is written
	 * first, which drops the cache of the user and sends the zero to the open pages, and then the row goes.
	 */
	protected function remove(int $userId): void
	{
		\CUserCounter::Set($userId, self::CODE, 0, \CUserCounter::ALL_SITES);
		UserCounterTable::delete([
			'USER_ID' => $userId,
			'SITE_ID' => \CUserCounter::ALL_SITES,
			'CODE' => self::CODE,
		]);
	}

	protected function lock(int $timeout): bool
	{
		return Application::getConnection()->lock(self::LOCK_NAME, $timeout);
	}

	protected function unlock(): void
	{
		Application::getConnection()->unlock(self::LOCK_NAME);
	}

	protected function log(string $message): void
	{
		AddMessage2Log('DeliveriesMenuCounter: ' . $message, self::MODULE_ID);
	}

	private function refreshHeld(): void
	{
		$recipients = $this->recipients();
		if ($recipients === [])
		{
			return;
		}

		$available = array_flip($this->availability()->filterAvailable(array_keys($recipients)));
		$todays = $this->todaysOf(array_keys(array_intersect_key($recipients, $available)));
		$values = [];
		foreach ($recipients as $userId => $stored)
		{
			if (!isset($available[$userId]))
			{
				$this->remove($userId);

				continue;
			}

			$today = $todays[$userId];
			$day = $today->format('Y-m-d');
			// One count per day, however many recipients are in it
			$values[$day] ??= array_sum($this->countsCache()->totals($today));
			if ($stored !== $values[$day])
			{
				$this->write($userId, $values[$day]);
			}
		}
	}

	/**
	 * The offsets {@see \CTimeZone::GetOffset()} forces for the users other than the current one, whose zone the core
	 * takes from the session: the zone of the record, else its last known offset, else the zone of the portal for a
	 * user without a record.
	 *
	 * @param list<int> $userIds
	 * @return array<int, int> user id => offset in seconds; the current user is absent
	 */
	private function offsetsOf(array $userIds): array
	{
		$currentUserId = $this->currentUserId();
		$userIds = array_values(array_filter($userIds, static fn (int $userId): bool => $userId !== $currentUserId));
		if (!\CTimeZone::OptionEnabled())
		{
			return array_fill_keys($userIds, 0);
		}

		$offsets = array_fill_keys($userIds, \CTimeZone::getTimezoneOffset(''));
		foreach (array_chunk($userIds, self::USER_BATCH) as $batch)
		{
			$rows = UserTable::query()
				->setSelect(['ID', 'TIME_ZONE', 'TIME_ZONE_OFFSET'])
				->whereIn('ID', $batch)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$timeZone = (string)$row['TIME_ZONE'];
				$offsets[(int)$row['ID']] = $timeZone === ''
					? (int)$row['TIME_ZONE_OFFSET']
					: \CTimeZone::getTimezoneOffset($timeZone)
				;
			}
		}

		return $offsets;
	}

	/**
	 * The user of the hit, zero without one.
	 */
	private function currentUserId(): int
	{
		global $USER;

		return $USER instanceof \CUser ? (int)$USER->GetID() : 0;
	}

	/**
	 * The number of the row of the user, null without a row: the value of the counter is zero in both cases.
	 */
	private function storedValue(int $userId): ?int
	{
		$row = UserCounterTable::query()
			->setSelect(['CNT'])
			->where('USER_ID', $userId)
			->where('SITE_ID', \CUserCounter::ALL_SITES)
			->where('CODE', self::CODE)
			->fetch()
		;

		return is_array($row) ? (int)$row['CNT'] : null;
	}
}
