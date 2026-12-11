<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\SystemException;
use Bitrix\Main\Update\Stepper;
use Bitrix\Recyclebin\Recyclebin;
use Bitrix\Recyclebin\Update\DataCompressionStepper;
use Bitrix\Tasks\Integration\Recyclebin\Manager;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Integration\Recyclebin\Repository\RecyclebinMemberRepository;

/**
 * Fills b_tasks_recyclebin_member with the members of the tasks that were moved to the recycle bin
 * before the index appeared. The members are taken from the MEMBERS payload of the record.
 *
 * A record whose members have failed to go to the index, when the task is moved to the recycle bin or by
 * the walk of the stepper, waits in b_tasks_recyclebin_member_pending: every step writes the records
 * of the queue again first, and the stepper goes on until the queue is empty.
 *
 * Until then, the records past the cursor and the records of the queue are known only by their payload,
 * so the lookup of the tasks of a user reads it there.
 *
 * The progress is told by ids: the recycle bin is too large to count its records.
 */
final class RecyclebinMemberIndexStepper extends Stepper
{
	private const LIMIT = 500;
	private const PENDING_LIMIT = 100;
	private const MEMBERS_PER_INSERT = 1000;
	private const BIND_DELAY = 60;
	/**
	 * Seconds between the steps once only the records the index keeps refusing are left in the queue, or once
	 * the walk is stuck at a record the queue keeps refusing.
	 */
	private const PENDING_PAUSE = 300;
	private const MEMBERS_ACTION = 'MEMBERS';
	private const SERIALIZED_USER_ID_KEY = 's:7:"USER_ID";';
	/** A member id that intval() reads only as itself: an int or a string of the canonical decimal digits. */
	private const SERIALIZED_CANONICAL_USER_ID = '/s:7:"USER_ID";(?:i:-?\d+;|s:\d+:"(?:0|-?[1-9]\d*)";)/';

	protected static $moduleId = 'tasks';

	private RecyclebinMemberRepository $repository;

	public function __construct(?RecyclebinMemberRepository $repository = null)
	{
		$this->repository = $repository ?? Container::getInstance()->get(RecyclebinMemberRepository::class);
	}

	public function execute(array &$option): bool
	{
		if (!Loader::includeModule('recyclebin'))
		{
			return self::FINISH_EXECUTION;
		}

		if (empty($option['indexed']) && empty($option['compressionStarted']))
		{
			self::startRecyclebinCompression();
			$option['compressionStarted'] = true;
		}

		$startTime = microtime(true);
		$resolvedCount = $this->indexPending($option);

		if (empty($option['indexed']))
		{
			$lastId = (int)($option['lastId'] ?? 0);
			if ($this->indexNextRecords($option))
			{
				if ($option['lastId'] === $lastId)
				{
					$this->pause($startTime);
				}

				return self::CONTINUE_EXECUTION;
			}

			$option['indexed'] = true;
		}

		if (!$this->hasPending())
		{
			return self::FINISH_EXECUTION;
		}

		if ($resolvedCount === 0)
		{
			$this->pause($startTime);
		}

		return self::CONTINUE_EXECUTION;
	}

	/**
	 * The id of the last record the stepper has indexed, null when it has nothing to walk: it has passed
	 * the last record or has never been bound, as on a fresh install, where every record goes to the index
	 * on its own. The records of the queue are not told by it.
	 */
	public static function getIndexedUpToId(): ?int
	{
		[$name, $option] = self::readOption();
		if ($name === null || !empty($option['indexed']))
		{
			return null;
		}

		return (int)($option['lastId'] ?? 0);
	}

	/**
	 * Binds the stepper for the records put in the queue. A stepper that is not bound is bound to write
	 * the queue alone, without walking the recycle bin again.
	 *
	 * A stepper finishing at the same time may leave the record in the queue until the next bind: the lookup
	 * of the tasks of a user finds it by its payload all the same.
	 */
	public static function bindForPending(): void
	{
		[$name] = self::readOption();
		if ($name === null)
		{
			Option::set(self::getOptionModuleId(), self::class, serialize(['indexed' => true]));
		}

		self::bind(self::BIND_DELAY);
	}

	/**
	 * A task of the user among the records the stepper has not indexed yet, found by their MEMBERS payload:
	 * the records past the cursor and the records of the queue. The walk stops at the first task found: one
	 * is enough to keep the user. The records are read in portions, so the memory does not grow with
	 * the recycle bin. Only a payload that may hold the user is unserialized.
	 *
	 * @return int[] The task found or none.
	 */
	public function getNotIndexedTaskIdsByUser(int $userId): array
	{
		if ($userId <= 0 || !Loader::includeModule('recyclebin'))
		{
			return [];
		}

		$filter = static fn (string $payload): bool => self::mayHaveMember($payload, $userId);

		$lastId = self::getIndexedUpToId();
		if ($lastId !== null)
		{
			while ($taskIds = $this->selectTaskIds($lastId))
			{
				$taskId = $this->findTaskOfUser($taskIds, $userId, $filter);
				if ($taskId !== null)
				{
					return [$taskId];
				}

				$lastId = array_key_last($taskIds);
			}
		}

		$lastId = 0;
		while ($recyclebinIds = $this->repository->getPendingIds($lastId, self::PENDING_LIMIT))
		{
			$taskId = $this->findTaskOfUser($this->selectPendingTaskIds($recyclebinIds), $userId, $filter);
			if ($taskId !== null)
			{
				return [$taskId];
			}

			$lastId = end($recyclebinIds);
		}

		return [];
	}

	/**
	 * @return array{0: ?string, 1: array} The name the option of the stepper is stored under, null when
	 *     the stepper is not bound, and the option.
	 */
	private static function readOption(): array
	{
		foreach ([self::class, '\\' . self::class] as $name)
		{
			$option = Option::get(self::getOptionModuleId(), $name);
			if ($option !== '')
			{
				$option = unserialize($option, ['allowed_classes' => false]);

				return [$name, is_array($option) ? $option : []];
			}
		}

		return [null, []];
	}

	/**
	 * The recycle bin leaves compression off while an older version of tasks reads its payload directly.
	 * Compression turned off on purpose stays off.
	 */
	private static function startRecyclebinCompression(): void
	{
		if (Option::get('recyclebin', 'data_compression') !== 'N')
		{
			DataCompressionStepper::start();
		}
	}

	private static function getOptionModuleId(): string
	{
		return 'main.stepper.' . self::$moduleId;
	}

	/**
	 * Indexes the next portion of the walk. A record whose members fail to go to the index goes to the queue:
	 * the walk goes on past it instead of stopping at it for good. A record that fails to go to the queue too
	 * stops the step before it, so the next step takes it again.
	 *
	 * @return bool Whether the walk goes on: false once it has passed the last record.
	 */
	private function indexNextRecords(array &$option): bool
	{
		$lastId = (int)($option['lastId'] ?? 0);

		if (!isset($option['startId']))
		{
			$option['startId'] = $lastId;
			$option['count'] = max(
				Recyclebin::getMaxId(Manager::MODULE_ID, Manager::TASKS_RECYCLEBIN_ENTITY) - $lastId,
				0,
			);
		}

		$taskIds = $this->selectTaskIds($lastId);
		if (empty($taskIds))
		{
			return false;
		}

		$option['lastId'] = $this->indexWalkedRecords($taskIds, $lastId);
		$option['steps'] = $option['lastId'] - (int)$option['startId'];
		// a task may have been moved to the recycle bin after the start
		$option['count'] = max((int)$option['count'], $option['steps']);

		return true;
	}

	/**
	 * @param array<int, int> $taskIds Task ids by record id.
	 * @param int $lastId The cursor before the portion.
	 *
	 * @return int The cursor past the portion: the record before the first one that has failed to go both
	 *     to the index and to the queue, the last record of the portion when there is none. The records past
	 *     the former are not written, so the next step writes each record once.
	 */
	private function indexWalkedRecords(array $taskIds, int $lastId): int
	{
		foreach ($this->indexRecords($taskIds) as $failedId)
		{
			try
			{
				$this->repository->addPending([$failedId]);
			}
			catch (\Exception $exception)
			{
				$this->writeToLog($exception);

				$recordIds = array_keys($taskIds);
				$position = array_search($failedId, $recordIds, true);

				return $position > 0 ? $recordIds[$position - 1] : $lastId;
			}
		}

		return array_key_last($taskIds);
	}

	/**
	 * Writes a portion of the queue to the index. A record written or gone from the recycle bin leaves
	 * the queue; a record that fails again stays there, and the next portion is taken past it.
	 *
	 * @return int The number of the records that have left the queue.
	 */
	private function indexPending(array &$option): int
	{
		try
		{
			$recyclebinIds = $this->repository->getPendingIds(
				(int)($option['pendingLastId'] ?? 0),
				self::PENDING_LIMIT,
			);
			$option['pendingLastId'] = count($recyclebinIds) === self::PENDING_LIMIT ? end($recyclebinIds) : 0;
			if (empty($recyclebinIds))
			{
				return 0;
			}

			$failedIds = iterator_to_array($this->indexRecords($this->selectPendingTaskIds($recyclebinIds)), false);
			$resolvedIds = array_diff($recyclebinIds, $failedIds);
			$this->repository->deletePending($resolvedIds);

			return count($resolvedIds);
		}
		catch (\Exception $exception)
		{
			$this->writeToLog($exception);

			return 0;
		}
	}

	private function hasPending(): bool
	{
		try
		{
			return !empty($this->repository->getPendingIds(0, 1));
		}
		catch (\Exception $exception)
		{
			$this->writeToLog($exception);

			return true;
		}
	}

	/**
	 * The period of the agent of a stepper is a second; the next step starts after the pause since this one
	 * has ended. The period is counted from the planned start of the run, so the step time is added.
	 *
	 * @see \CAgent::ExecuteAgents
	 */
	private function pause(float $startTime): void
	{
		global $pPERIOD;
		$pPERIOD = (int)ceil(microtime(true) - $startTime) + self::PENDING_PAUSE;
	}

	/**
	 * A record whose members fail to go to the index or whose MEMBERS payload cannot be read is logged and
	 * yielded, in the order of the records. The records past it are written only when the iteration goes on:
	 * one that stops at the record leaves them out of the index. A record without MEMBERS has nothing to write
	 * and is not yielded.
	 *
	 * @param array<int, int> $taskIds Task ids by record id.
	 *
	 * @return \Generator<int, int> The records whose members have failed to go to the index.
	 */
	private function indexRecords(array $taskIds): \Generator
	{
		$indexedIds = [];

		try
		{
			$this->addMembers($taskIds, $indexedIds);

			return;
		}
		catch (\Exception $exception)
		{
			$this->writeToLog($exception);
		}

		// the rest of the portion goes record by record, so only the failing records are left out
		foreach (array_diff_key($taskIds, $indexedIds) as $recordId => $taskId)
		{
			try
			{
				$this->addMembers([$recordId => $taskId], $indexedIds);
			}
			catch (\Exception $exception)
			{
				$this->writeToLog($exception);

				yield $recordId;
			}
		}
	}

	/**
	 * Adds the members of the records with a statement per MEMBERS_PER_INSERT members or so: the members
	 * of a record never go in two parts, so a record with more members goes alone.
	 *
	 * @param array<int, int> $taskIds Task ids by record id.
	 * @param array<int, int> $indexedIds Task ids by record id of the records whose members are in the index.
	 *
	 * @throws SystemException When the MEMBERS payload of a record cannot be read: the members of the records
	 *     before it may be left unwritten.
	 */
	private function addMembers(array $taskIds, array &$indexedIds): void
	{
		$members = [];
		$count = 0;

		foreach ($this->readMemberIds($taskIds) as $recordId => $userIds)
		{
			if ($userIds === null)
			{
				throw new SystemException('The MEMBERS payload of the record ' . $recordId . ' cannot be read');
			}

			if ($count > 0 && $count + count($userIds) > self::MEMBERS_PER_INSERT)
			{
				$this->repository->addMany($members);
				$indexedIds += array_intersect_key($taskIds, $members);
				$members = [];
				$count = 0;
			}

			$members[$recordId] = [$taskIds[$recordId], $userIds];
			$count += count($userIds);
		}

		if (!empty($members))
		{
			$this->repository->addMany($members);
		}

		$indexedIds += $taskIds;
	}

	/**
	 * @return array<int, int> Task ids by record id, in the order of the records.
	 */
	private function selectTaskIds(int $lastId): array
	{
		$entityIds = Recyclebin::getEntityIdsAfter(
			Manager::MODULE_ID,
			Manager::TASKS_RECYCLEBIN_ENTITY,
			$lastId,
			self::LIMIT,
		);

		return array_map('intval', $entityIds);
	}

	/**
	 * @param int[] $recyclebinIds Records of the queue.
	 *
	 * @return array<int, int> Task ids by record id of the records still in the recycle bin.
	 */
	private function selectPendingTaskIds(array $recyclebinIds): array
	{
		$entityIds = Recyclebin::getEntityIds(
			Manager::MODULE_ID,
			Manager::TASKS_RECYCLEBIN_ENTITY,
			$recyclebinIds,
		);

		return array_map('intval', $entityIds);
	}

	/**
	 * @param array<int, int> $taskIds Task ids by record id.
	 */
	private function findTaskOfUser(array $taskIds, int $userId, \Closure $filter): ?int
	{
		foreach ($this->readMemberIds($taskIds, $filter) as $recordId => $userIds)
		{
			if ($userIds !== null && in_array($userId, $userIds, true))
			{
				return $taskIds[$recordId];
			}
		}

		return null;
	}

	/**
	 * Whether the serialized MEMBERS payload may hold the user, told by the bytes of the payload. Never false
	 * for a payload that holds the user: a member id written other than canonically keeps the payload in.
	 */
	private static function mayHaveMember(string $payload, int $userId): bool
	{
		$id = (string)$userId;
		if (
			str_contains($payload, self::SERIALIZED_USER_ID_KEY . 'i:' . $id . ';')
			|| str_contains($payload, self::SERIALIZED_USER_ID_KEY . 's:' . strlen($id) . ':"' . $id . '";')
		)
		{
			return true;
		}

		return
			substr_count($payload, self::SERIALIZED_USER_ID_KEY)
			!== preg_match_all(self::SERIALIZED_CANONICAL_USER_ID, $payload)
		;
	}

	/**
	 * @param array<int, int> $taskIds Task ids by record id.
	 * @param (\Closure(string): bool)|null $filter Tells the payloads worth unserializing.
	 *
	 * @return \Generator<int, int[]|null> User ids by record id, null for a payload that cannot be read; a record
	 *     without MEMBERS or with a payload the filter has left out is left out.
	 */
	private function readMemberIds(array $taskIds, ?\Closure $filter = null): \Generator
	{
		foreach (Recyclebin::getPayloads(array_keys($taskIds), self::MEMBERS_ACTION) as $recordId => $payload)
		{
			if ($filter !== null && !$filter($payload))
			{
				continue;
			}

			$members = unserialize($payload, ['allowed_classes' => false]);

			yield $recordId => is_array($members) ? array_map('intval', array_column($members, 'USER_ID')) : null;
		}
	}
}
