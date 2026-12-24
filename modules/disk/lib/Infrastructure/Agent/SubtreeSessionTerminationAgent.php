<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeTerminationCursor;
use Bitrix\Disk\Internal\Service\SessionTermination\SubtreeSessionTerminator;
use Bitrix\Main\Application;

/**
 * Goes on with the termination of sessions in a subtree whose pass left sessions open. Heirs tell which terminator
 * walks the subtree ({@see self::getTerminator()}), the prefix of the lock of an object ({@see self::getLockPrefix()})
 * and whether the agent still has a reason to run ({@see self::mayRun()}); the name of an heir is the name of its
 * agents, so the agents of different heirs never meet.
 *
 * The rest of a subtree a pass ran out of time on is gone over a minute later: until then an editor who lost the
 * access may still save. A round which ended with a drop the server did not take is repeated after a longer pause,
 * since the server is likely to be away for a while; the editor server keeps a document for a day, so the agent gives
 * up after about a day of such rounds. An object has one agent at most: a new run replaces it.
 *
 * The agent carries the run it was put for, since the passes of two runs of one object may overlap: the pass of
 * the earlier one may have gone over a document before the later run took the right away, so its cursor and its
 * end tell nothing of the later run. A pass settles the agent of its own run only; the round of a later run
 * starts from the beginning and goes over everything the earlier one would have (Bitrix24 task 794050).
 */
abstract class SubtreeSessionTerminationAgent
{
	public const CONTINUATION_INTERVAL = 60;
	public const RETRY_INTERVAL = 900;
	private const MAX_ATTEMPTS = 96;
	private const LOCK_TIMEOUT = 5;

	abstract protected static function getTerminator(): SubtreeSessionTerminator;

	/**
	 * @return string the prefix of the name of the lock of an object, the id of the object follows it
	 */
	abstract protected static function getLockPrefix(): string;

	/**
	 * Tells whether the agent still has a reason to run for the object, e.g. it has not left the place it was put for.
	 */
	protected static function mayRun(BaseObject $object): bool
	{
		return true;
	}

	/**
	 * Tells whether one run of an object came after another. Runs are not ordered unless an heir says so; an agent
	 * of a later run is never replaced by an earlier one, see self::schedule().
	 */
	protected static function isLaterRun(int $run, int $thanRun): bool
	{
		return false;
	}

	/**
	 * Tells whether the agents are put by self::replace(), which may take away the record of an agent the scheduler
	 * is about to call: such an agent checks its record is still there before its pass, see self::isInPlace().
	 */
	protected static function isReplaced(): bool
	{
		return false;
	}

	/**
	 * Puts the agent of a run in place of any agent of the object but that of a later run.
	 *
	 * @param int $run the run the agent goes on with, see self::settle(); 0 for none
	 */
	public static function schedule(int $objectId, RightsRevokeTerminationCursor $cursor, int $run = 0): void
	{
		$isLocked = self::lock($objectId);
		try
		{
			$agents = self::findAgentsOf($objectId);
			if (self::hasAgentOfLaterRun($agents, $run))
			{
				return;
			}
			foreach (array_keys($agents) as $agentId)
			{
				\CAgent::Delete($agentId);
			}
			self::add($objectId, $cursor, $run);
		}
		finally
		{
			if ($isLocked)
			{
				self::unlock($objectId);
			}
		}
	}

	/**
	 * Puts the agent of a run in place of any agent of the object, as self::schedule() does, but no later than the
	 * earliest of the replaced ones would have run: the round of the new agent covers theirs, which may be due sooner
	 * than its own interval, or overdue and not taken by the scheduler yet. An agent the scheduler has taken gives no
	 * time: the new one would start beside its round. The scheduler may have read an overdue agent into its list and
	 * not locked it yet: called after the replacement, such an agent finds its record gone and does no pass
	 * ({@see self::isInPlace()}). A record gives its time only when it is taken away while the scheduler has not taken
	 * it, in one statement ({@see self::deleteIfNotTaken()}), so the check of the agent cannot come in between.
	 *
	 * The agents of the object are changed under its lock only, so two replacements never mix. A replacement which
	 * does not get the lock in time leaves the agents as they are and is done later by an agent of its own
	 * ({@see self::replaceLater()}).
	 *
	 * @param int $run the run the agent goes on with, see self::settle()
	 */
	public static function replace(int $objectId, RightsRevokeTerminationCursor $cursor, int $run): void
	{
		if (!self::tryReplace($objectId, $cursor, $run))
		{
			\CAgent::AddAgent(
				self::getReplacementName($objectId, $cursor, $run),
				'disk',
				'N',
				self::CONTINUATION_INTERVAL,
				next_exec: self::getNextExec(self::CONTINUATION_INTERVAL),
				existError: false,
			);
		}
	}

	/**
	 * Does the replacement which did not get the lock of the object in time, see self::replace(); the arguments are
	 * those of self::run().
	 */
	public static function replaceLater(
		int $objectId,
		int $resumeAfterId,
		int $hasFailures,
		int $continuation,
		int $resumeDepth,
		int $roundStartedAt,
		int $run,
	): string
	{
		$object = BaseObject::loadById($objectId);
		if (!$object instanceof BaseObject || !static::mayRun($object))
		{
			return '';
		}

		$cursor = new RightsRevokeTerminationCursor(
			$resumeAfterId,
			$hasFailures === 1,
			$continuation === 1,
			$resumeDepth === -1 ? null : $resumeDepth,
			$roundStartedAt > 0 ? $roundStartedAt : null,
		);
		if (self::tryReplace($objectId, $cursor, $run))
		{
			return '';
		}

		global $pPERIOD;
		$pPERIOD = self::CONTINUATION_INTERVAL;

		return self::getReplacementName($objectId, $cursor, $run);
	}

	/**
	 * @return bool false when the lock of the object is not got in time, and nothing is changed
	 */
	private static function tryReplace(int $objectId, RightsRevokeTerminationCursor $cursor, int $run): bool
	{
		if (!self::lock($objectId))
		{
			return false;
		}
		try
		{
			$inherited = null;
			foreach (self::findDueTimesOf($objectId) as $agentId => $dueAt)
			{
				if ($dueAt !== null && self::deleteIfNotTaken($agentId, $dueAt))
				{
					$inherited = $inherited === null ? $dueAt : min($inherited, $dueAt);

					continue;
				}
				\CAgent::Delete($agentId);
			}
			$agentId = self::add($objectId, $cursor, $run);
			if ($inherited !== null && $agentId > 0)
			{
				self::bringForward($agentId, $inherited);
			}
		}
		finally
		{
			self::unlock($objectId);
		}

		return true;
	}



	/**
	 * Hands what the pass of a run has left open to its agent, or takes the agent away when the pass has left
	 * nothing open. The agent of another run of the object is left as it is, unless the runs are ordered and it is
	 * of an earlier one: the round of a later run covers an earlier one.
	 */
	public static function settle(int $objectId, int $run, ?RightsRevokeTerminationCursor $cursor): void
	{
		$isLocked = self::lock($objectId);
		try
		{
			$agentIds = self::findAgentsOf($objectId);
			if (self::hasAgentOfLaterRun($agentIds, $run))
			{
				return;
			}
			$replacedAgentIds = array_keys(array_filter(
				$agentIds,
				static fn(string $name): bool => str_ends_with($name, ", {$run});")
					|| static::isLaterRun($run, self::getRunOf($name)),
			));
			if ($agentIds !== [] && $replacedAgentIds === [])
			{
				return;
			}

			foreach ($replacedAgentIds as $agentId)
			{
				\CAgent::Delete($agentId);
			}
			if ($cursor !== null)
			{
				self::add($objectId, $cursor, $run);
			}
		}
		finally
		{
			if ($isLocked)
			{
				self::unlock($objectId);
			}
		}
	}

	/**
	 * Tells whether an agent of the object is put: a pass left something open, or the first pass has not ended yet.
	 */
	public static function hasAgentsOf(int $objectId): bool
	{
		return self::findAgentsOf($objectId) !== [];
	}

	/**
	 * The agents of the object are taken away, when a pass has left nothing open.
	 */
	public static function unschedule(int $objectId): void
	{
		self::removeAgentsOf($objectId);
	}

	/**
	 * @param int $attempt the round of repeated drops, from 1
	 * @param int $hasFailures 1 when a drop failed earlier in the round being gone on with
	 * @param int $continuation 1 when the round is gone on with after $resumeAfterId, 0 when a new one starts;
	 *     an agent put before the flag existed has none, and tells it by $resumeAfterId alone
	 * @param int $resumeDepth the depth of $resumeAfterId in the subtree; an agent put before the depth was kept
	 *     has none, and its round starts afresh
	 * @param int $roundStartedAt the timestamp the round started at, put together with the depth
	 * @param int $run the run the agent was put for; an agent put before the run was kept has none
	 */
	public static function run(
		int $objectId,
		int $attempt,
		int $resumeAfterId = 0,
		int $hasFailures = 0,
		int $continuation = -1,
		int $resumeDepth = -1,
		int $roundStartedAt = 0,
		int $run = 0,
	): string
	{
		$object = BaseObject::loadById($objectId);
		if (!$object instanceof BaseObject || !static::mayRun($object))
		{
			return '';
		}

		if (static::isReplaced())
		{
			// the name the agent was called by: the arguments given, as every form of the name writes them
			$name = static::class . '::run(' . implode(', ', func_get_args()) . ');';
			if (!self::isInPlace($objectId, $name))
			{
				return '';
			}
		}

		$cursor = static::getTerminator()->terminateAll($object, new RightsRevokeTerminationCursor(
			$resumeAfterId,
			$hasFailures === 1,
			$continuation < 0 ? null : $continuation === 1,
			$resumeDepth === -1 ? null : $resumeDepth,
			$roundStartedAt > 0 ? $roundStartedAt : null,
		));
		if ($cursor === null)
		{
			return '';
		}

		if (!$cursor->isContinuation())
		{
			if ($attempt >= self::MAX_ATTEMPTS)
			{
				return '';
			}
			$attempt++;
		}

		// the interval of the next run, read by CAgent::ExecuteAgents() after this one
		global $pPERIOD;
		$pPERIOD = self::getInterval($cursor);

		return self::getName($objectId, $attempt, $cursor, $run);
	}

	public static function getName(
		int $objectId,
		int $attempt,
		RightsRevokeTerminationCursor $cursor,
		int $run = 0,
	): string
	{
		$hasFailures = (int)$cursor->hasFailures;
		$continuation = (int)$cursor->isContinuation();

		$resumeAfterId = $cursor->resumeAfterId;
		$place = $cursor->resumeDepth === null
			? ''
			: ", {$cursor->resumeDepth}, " . (int)$cursor->roundStartedAt
		;
		if ($run > 0)
		{
			// the run goes last, so the place is written out even when the cursor has none
			$place = $place === '' ? ", -1, 0, {$run}" : "{$place}, {$run}";
		}

		return static::class
			. "::run({$objectId}, {$attempt}, {$resumeAfterId}, {$hasFailures}, {$continuation}{$place});"
		;
	}

	public static function getInterval(RightsRevokeTerminationCursor $cursor): int
	{
		return $cursor->isContinuation() ? self::CONTINUATION_INTERVAL : self::RETRY_INTERVAL;
	}

	/**
	 * @return int the id of the agent, 0 when it is not added
	 */
	private static function add(int $objectId, RightsRevokeTerminationCursor $cursor, int $run): int
	{
		$interval = self::getInterval($cursor);

		return (int)\CAgent::AddAgent(
			self::getName($objectId, 1, $cursor, $run),
			'disk',
			'N',
			$interval,
			next_exec: self::getNextExec($interval),
			existError: false,
		);
	}

	/**
	 * @param array<int, string> $agents the names of the agents of an object by their ids
	 */
	private static function hasAgentOfLaterRun(array $agents, int $run): bool
	{
		foreach ($agents as $name)
		{
			if (static::isLaterRun(self::getRunOf($name), $run))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return int the run of the agent named so, 0 for an agent put before the run was kept
	 */
	private static function getRunOf(string $name): int
	{
		if (preg_match('/::run\(([^)]*)\);$/', $name, $matches) !== 1)
		{
			return 0;
		}

		return (int)(explode(',', $matches[1])[7] ?? 0);
	}

	private static function getNextExec(int $interval): string
	{
		return \ConvertTimeStamp(time() + \CTimeZone::GetOffset() + $interval, 'FULL');
	}

	private static function removeAgentsOf(int $objectId): void
	{
		foreach (array_keys(self::findAgentsOf($objectId)) as $agentId)
		{
			\CAgent::Delete($agentId);
		}
	}

	/**
	 * @return array<int, string> the names of the agents of the object by their ids
	 */
	private static function findAgentsOf(int $objectId): array
	{
		// the comma after the id keeps the agents of the object 12 apart from those of the object 123
		$agents = \CAgent::GetList(['ID' => 'ASC'], [
			'MODULE_ID' => 'disk',
			'NAME' => static::class . "::run({$objectId},%",
		]);
		$names = [];
		while ($agent = $agents->Fetch())
		{
			$names[(int)$agent['ID']] = (string)$agent['NAME'];
		}

		return $names;
	}

	/**
	 * @return array<int, string|null> the times of the next runs of the agents of the object, as the database keeps
	 *     them ('Y-m-d H:i:s'), by their ids; null for an agent the scheduler has taken: it runs, or its lock
	 *     (DATE_CHECK) is still on, by the clock of the database as the scheduler tells it
	 */
	private static function findDueTimesOf(int $objectId): array
	{
		$agentIds = array_keys(self::findAgentsOf($objectId));
		if ($agentIds === [])
		{
			return [];
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$rows = $connection->query(
			'SELECT ID, ' . $helper->formatDate('YYYY-MM-DD HH:MI:SS', 'NEXT_EXEC') . ' AS DUE_AT,'
			. " CASE WHEN RUNNING = 'Y' OR DATE_CHECK > " . $helper->getCurrentDateTimeFunction()
			. " THEN 'Y' ELSE 'N' END AS IS_TAKEN"
			. ' FROM b_agent WHERE ID IN (' . implode(', ', $agentIds) . ')'
		);
		$dueTimes = [];
		while ($row = $rows->fetch())
		{
			$dueTimes[(int)$row['ID']] = $row['IS_TAKEN'] === 'Y' ? null : (string)$row['DUE_AT'];
		}

		return $dueTimes;
	}


	/**
	 * Tells whether the record of the agent is still there. The scheduler calls the agents it has read into its list,
	 * and self::replace() may have taken the record away since: the round is then the new agent's. The scheduler puts
	 * RUNNING before the call, so a record still there is taken and gives no time to a replacement after the check.
	 */
	private static function isInPlace(int $objectId, string $name): bool
	{
		return in_array($name, self::findAgentsOf($objectId), true);
	}


	/**
	 * Takes the record away if the scheduler has not taken it, by the condition the scheduler takes records by, and
	 * if it is due at the time read: one statement keeps it apart from the scheduler and from the agent's own check.
	 *
	 * @param string $dueAt the time of the next run read, as the database keeps it ('Y-m-d H:i:s')
	 */
	private static function deleteIfNotTaken(int $agentId, string $dueAt): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		// the time read has no fractions of a second, the record may have them
		$connection->queryExecute(
			'DELETE FROM b_agent WHERE ID = ' . $agentId
			. " AND RUNNING = 'N'"
			. ' AND (DATE_CHECK IS NULL OR DATE_CHECK <= ' . $helper->getCurrentDateTimeFunction() . ')'
			. ' AND NEXT_EXEC >= ' . $helper->getCharToDateFunction($helper->forSql($dueAt))
			. ' AND NEXT_EXEC < ' . $helper->getCharToDateFunction(self::addSecond($dueAt))
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * Brings the next run of the agent forward to the time, as the database keeps it ('Y-m-d H:i:s').
	 */
	private static function bringForward(int $agentId, string $dueAt): void
	{
		$connection = Application::getConnection();
		$dueAtSql = $connection->getSqlHelper()->getCharToDateFunction($connection->getSqlHelper()->forSql($dueAt));
		$connection->queryExecute(
			'UPDATE b_agent SET NEXT_EXEC = ' . $dueAtSql . ' WHERE ID = ' . $agentId . ' AND NEXT_EXEC > ' . $dueAtSql
		);
	}

	private static function addSecond(string $dueAt): string
	{
		return (new \DateTimeImmutable($dueAt, new \DateTimeZone('UTC')))->modify('+1 second')->format('Y-m-d H:i:s');
	}

	private static function getReplacementName(int $objectId, RightsRevokeTerminationCursor $cursor, int $run): string
	{
		return static::class
			. "::replaceLater({$objectId}, {$cursor->resumeAfterId}, " . (int)$cursor->hasFailures
			. ', ' . (int)$cursor->isContinuation() . ', ' . ($cursor->resumeDepth ?? -1)
			. ', ' . (int)$cursor->roundStartedAt . ", {$run});"
		;
	}


	/**
	 * The agents of an object are read and replaced by the passes of its runs, which may run at once.
	 * A lock not got in time leaves the change unguarded rather than lost.
	 */
	private static function lock(int $objectId): bool
	{
		return Application::getConnection()->lock(self::getLockName($objectId), self::LOCK_TIMEOUT);
	}

	private static function unlock(int $objectId): void
	{
		Application::getConnection()->unlock(self::getLockName($objectId));
	}

	private static function getLockName(int $objectId): string
	{
		return static::getLockPrefix() . $objectId;
	}
}
