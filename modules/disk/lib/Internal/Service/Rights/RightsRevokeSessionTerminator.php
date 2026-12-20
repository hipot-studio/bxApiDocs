<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Rights;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\OnlyOffice\Service\OnlyOfficeSessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationServiceFactory;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Infrastructure\Agent\RightsRevokeSessionTerminationAgent;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/**
 * Ends the sessions of editing that a revoke of rights has left without a right behind them, the way the
 * popup "Access" does it after a save: a recipient whose right was taken back must not go on editing the
 * document in an editor opened before.
 *
 * Whether a session still has its right is read from the materialized rights, which RightsManager rebuilds
 * in background jobs of its own. The job below therefore runs after those - its priority is below every one
 * RightsManager hands out - and the boards inside a folder are looked for there as well, so that the request
 * that revoked the rights does not walk the subtree.
 *
 * A pass is bounded in time, since every drop the document server does not answer costs a network timeout: the
 * time is asked before every drop, not only before every object, and a document with many sessions is left in
 * the middle when it runs out. Whatever a pass leaves open is handed to an agent: the rest of the subtree, from the
 * document left in the middle on, is gone over shortly after, and a round over the subtree which ended with a drop
 * failed is repeated later, until a round passes with no drop failed.
 *
 * The documents of the subtree are read in portions from the cursor on - a depth after another, by id at a depth -
 * and the time of a pass counts the reading as well: a pass of a large subtree reads no more than it gets to go
 * over, and a round reads every row of the subtree once. A document moved during the round to a depth gone over
 * already is found at the end of the round by the time of its move.
 *
 * The sessions of the documents of a portion are looked for by one query, made again for the rest of the portion
 * when a slow drop has aged it: a document with no session costs no query and no service of an engine, so the work
 * of a pass grows with the documents being edited and the time of the drops, not with the size of the subtree
 * (Bitrix24 task 783431).
 */
class RightsRevokeSessionTerminator
{
	private const JOB_PRIORITY = Application::JOB_PRIORITY_LOW;

	/**
	 * Seconds after which the first pass starts no new object nor drop. It runs after the response has been sent,
	 * where the whole subtree used to be gone over with no limit at all, so it is limited generously: only a subtree
	 * whose drops time out one after another is left to the agent. A network wait is not counted by
	 * max_execution_time on Linux, so the limit of the worker is no reason to keep the pass shorter.
	 *
	 * The limit is asked before a drop, so a pass may go past it by one drop the server does not answer: by the
	 * timeouts of the client of the command service, up to about fifteen seconds.
	 */
	public const FIRST_PASS_TIME_BUDGET = 30;

	/**
	 * Seconds after which a pass of the agent starts no new object nor drop, going past it by one drop at most the
	 * same way; the agent runs on the hits of the portal.
	 */
	public const AGENT_PASS_TIME_BUDGET = 10;

	/**
	 * Rows of the subtree read at once. A pass reads the next portion only while it has time left.
	 */
	public const PORTION_SIZE = 100;

	/**
	 * Seconds after which the sessions read for the rest of a portion are read again before its next object. Only
	 * a drop the document server is slow to answer makes the pass wait that long; a pass reads the sessions of a
	 * portion no more often than once in this time, whatever the sessions of its documents.
	 */
	public const PORTION_SESSIONS_MAX_AGE = 1;

	/**
	 * The ids of the objects of the portion being gone over, keyed by themselves.
	 *
	 * @var array<int, int>
	 */
	private array $portionObjectIds = [];

	/**
	 * The engines of the active sessions of the objects of the portion not gone over yet, read when the first of
	 * them is asked of; null until then. A session opened on the portion after that read is opened by someone with
	 * the right: the pass runs after the rights have been rebuilt, see self::JOB_PRIORITY. A session may turn active
	 * again without a check of the right, though - a person who left the editor comes back to it - so a read older
	 * than self::PORTION_SESSIONS_MAX_AGE is made again: the rest of the portion is asked of at about the time it is
	 * gone over, as when every document was asked of by itself.
	 *
	 * @var array<int, DocumentService[]>|null
	 */
	private ?array $portionServices = null;

	/** The time self::$portionServices was read at. */
	private float $portionReadAt = 0.0;

	/**
	 * Ends the sessions left without a right after the response has been sent.
	 *
	 * A round of the agent is put first, as a safeguard: should the process die in the middle of the pass, the
	 * agent goes over the subtree anyway. What the pass leaves open replaces it, and a pass with nothing left open
	 * takes it away. The agent is one per object, so a pass of an earlier revoke which ends with nothing left open
	 * takes away the safeguard of a later revoke of the same object whose pass is still going on - a narrow window,
	 * in which that later pass ends the sessions all the same unless its process dies.
	 */
	public function scheduleFor(BaseObject $object, int $operatorId): void
	{
		Application::getInstance()->addBackgroundJob(
			function () use ($object): void {
				$objectId = (int)$object->getId();
				$this->scheduleRetry($objectId, new RightsRevokeTerminationCursor());

				$cursor = $this->terminateAll($object, null, self::FIRST_PASS_TIME_BUDGET);
				if ($cursor !== null)
				{
					$this->scheduleRetry($objectId, $cursor);
				}
				else
				{
					$this->cancelRetry($objectId);
				}
			},
			[],
			self::JOB_PRIORITY,
		);
	}

	/**
	 * Goes over the object and the documents inside it from the cursor on: a depth after another, by id at a depth.
	 *
	 * @return RightsRevokeTerminationCursor|null null when a whole round over the subtree has passed with no drop
	 *     failed; otherwise where to go on: after the last object gone over when the time ran out, or a new round
	 *     when this one has ended with a drop failed
	 */
	public function terminateAll(
		BaseObject $object,
		?RightsRevokeTerminationCursor $from = null,
		int $timeBudget = self::AGENT_PASS_TIME_BUDGET,
	): ?RightsRevokeTerminationCursor
	{
		$isContinuation = $from !== null && $from->isContinuation();
		$hasFailures = $isContinuation && $from->hasFailures;
		// a cursor put before the depth was kept tells no place in the order of depths: its round starts afresh
		$isResumed = $isContinuation && $from->resumeDepth !== null && $from->roundStartedAt !== null;
		$resumeDepth = $isResumed ? $from->resumeDepth : 0;
		$resumeAfterId = $isResumed ? $from->resumeAfterId : 0;
		$roundStartedAt = $isResumed ? $from->roundStartedAt : $this->getRoundStartTime();

		$deadline = $this->getTime() + $timeBudget;
		// what an earlier pass of the same service has read of its sessions is not taken for this one
		$this->startPortion([]);

		// the first drop of a pass is made whatever the time, so that every pass moves on
		$hasDropped = false;
		$mayStartDrop = function () use (&$hasDropped, $deadline): bool {
			if ($hasDropped && $this->getTime() >= $deadline)
			{
				return false;
			}
			$hasDropped = true;

			return true;
		};

		$last = null;
		// the reads of the subtree count in the time of the pass; a portion read before its first object is gone
		// over is read whatever the time, so that every pass moves on
		$mayRead = function () use (&$last, $deadline): bool {
			return $last === null || $this->getTime() < $deadline;
		};

		// an original reached again through a link of a later portion is not gone over twice in the pass
		$seen = [];
		$objects = $this->walkObjects(
			$object,
			$resumeDepth,
			$resumeAfterId,
			!$isResumed,
			$roundStartedAt,
			$mayRead,
		);
		foreach ($objects as $position => $item)
		{
			[$depth, $id] = $position;
			$realObjectId = (int)$item->getId();
			if (isset($seen[$realObjectId]))
			{
				$last = [$depth, $id];

				continue;
			}
			// the first object is gone over whatever the time, so that every pass moves on
			if ($last !== null && $this->getTime() >= $deadline)
			{
				return new RightsRevokeTerminationCursor($last[1], $hasFailures, true, $last[0], $roundStartedAt);
			}

			$isInterrupted = false;
			if (!$this->terminate($item, $mayStartDrop, $isInterrupted))
			{
				$hasFailures = true;
			}
			if ($isInterrupted)
			{
				// the next pass starts with this very object: the sessions it has not ended yet are found again
				return new RightsRevokeTerminationCursor($id - 1, $hasFailures, true, $depth, $roundStartedAt);
			}
			$seen[$realObjectId] = true;
			$last = [$depth, $id];
		}

		if (!$objects->getReturn())
		{
			// the time ran out before the next portion
			return new RightsRevokeTerminationCursor($last[1], $hasFailures, true, $last[0], $roundStartedAt);
		}

		return $hasFailures ? new RightsRevokeTerminationCursor() : null;
	}

	protected function scheduleRetry(int $objectId, RightsRevokeTerminationCursor $cursor): void
	{
		RightsRevokeSessionTerminationAgent::schedule($objectId, $cursor);
	}

	protected function cancelRetry(int $objectId): void
	{
		RightsRevokeSessionTerminationAgent::unschedule($objectId);
	}

	/**
	 * The services of the engines whose sessions the object has: none, and no query, for an object of the portion
	 * without a session.
	 *
	 * @return SessionTerminationService[]
	 */
	protected function createTerminationServices(BaseObject $object): array
	{
		$objectId = (int)$object->getId();
		$services = $this->getActiveServices($objectId);
		$this->leavePortion($objectId);

		return $services === [] ? [] : $this->createTerminationServicesFor($object, $services);
	}

	/**
	 * @param DocumentService[] $services the engines of the active sessions of the object
	 * @return SessionTerminationService[]
	 */
	protected function createTerminationServicesFor(BaseObject $object, array $services): array
	{
		return (new SessionTerminationServiceFactory($object))->createForServices($services);
	}

	/**
	 * @param int[] $objectIds
	 * @return array<int, DocumentService[]> the engines of the active sessions by the id of the object
	 */
	protected function findActiveServices(array $objectIds): array
	{
		return SessionTerminationServiceFactory::findActiveServicesByObjectIds($objectIds);
	}

	protected function getTime(): float
	{
		return microtime(true);
	}

	/**
	 * @param int[] $ids
	 * @return BaseObject[]
	 */
	protected function loadRealObjects(array $ids): array
	{
		return BaseObject::loadBatchById($ids);
	}

	/**
	 * The subtree is walked without the rights of the operator: a file he may not read is still edited by
	 * those who reach it through the folder, and nothing found here goes back to him.
	 *
	 * The query runs along the index of the paths (PARENT_ID, DEPTH_LEVEL, OBJECT_ID): one depth, after the
	 * cursor, up to the limit, so that a portion reads the rows after the cursor only and no sort is made.
	 *
	 * @return BaseObject[] files and links to them at the depth, by id in ascending order
	 */
	protected function findDocumentsInside(Folder $folder, int $depth, int $afterId, int $limit): array
	{
		return $folder->getDescendants(
			Driver::getInstance()->getFakeSecurityContext(),
			[
				'filter' => [
					'=TYPE' => ObjectTable::TYPE_FILE,
					'@TYPE_FILE' => [TypeFile::FLIPCHART, TypeFile::DOCUMENT, TypeFile::PDF],
					'=PATH_CHILD.DEPTH_LEVEL' => $depth,
					'>PATH_CHILD.OBJECT_ID' => $afterId,
					// the same bound on the object: PostgreSQL does not carry it over the join, and a merge join
					// would read the primary key from its start
					'>ID' => $afterId,
				],
				'order' => ['PATH_CHILD.OBJECT_ID' => 'ASC'],
				'limit' => $limit,
			],
			null,
		);
	}

	/**
	 * @return int|null the depth nearest below the given one at which the folder holds anything
	 */
	protected function findNextDepth(Folder $folder, int $depth): ?int
	{
		$row = ObjectPathTable::query()
			->setSelect(['DEPTH_LEVEL'])
			->where('PARENT_ID', (int)$folder->getId())
			->where('DEPTH_LEVEL', '>', $depth)
			->setOrder(['DEPTH_LEVEL' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? (int)$row['DEPTH_LEVEL'] : null;
	}

	/**
	 * The documents of the subtree moved since the round started: a move marks the moved object and everything
	 * inside it with the time of the move (ObjectTable::updateSyncTime()). The query runs along an index of that
	 * time, so it reads the objects changed since the round started only, and the membership in the subtree is
	 * a probe per row.
	 * A second is taken off the start: the time of the move is kept in whole seconds.
	 *
	 * @return BaseObject[] files and links to them, by id in ascending order
	 */
	protected function findMovedDocumentsInside(Folder $folder, int $since, int $afterId, int $limit): array
	{
		return $folder->getDescendants(
			Driver::getInstance()->getFakeSecurityContext(),
			[
				'filter' => [
					'=TYPE' => ObjectTable::TYPE_FILE,
					'@TYPE_FILE' => [TypeFile::FLIPCHART, TypeFile::DOCUMENT, TypeFile::PDF],
					'>=SYNC_UPDATE_TIME' => DateTime::createFromTimestamp($since - 1),
					'>ID' => $afterId,
				],
				'order' => ['ID' => 'ASC'],
				'limit' => $limit,
				'subtree_check' => ObjectTable::SUBTREE_CHECK_EXISTS,
			],
			null,
		);
	}

	protected function getPortionSize(): int
	{
		return self::PORTION_SIZE;
	}

	protected function getRoundStartTime(): int
	{
		return time();
	}

	/**
	 * The sessions of a portion are read when the first of its objects is asked of, and again for the rest of it
	 * once the read has aged, see self::$portionServices; an object out of the portion is read by itself.
	 *
	 * @return DocumentService[]
	 */
	private function getActiveServices(int $objectId): array
	{
		if (!isset($this->portionObjectIds[$objectId]))
		{
			return $this->findActiveServices([$objectId])[$objectId] ?? [];
		}

		$isAged = $this->getTime() - $this->portionReadAt >= self::PORTION_SESSIONS_MAX_AGE;
		if ($this->portionServices !== null && $isAged)
		{
			$this->portionServices = null;
		}
		if ($this->portionServices === null)
		{
			$this->portionServices = $this->findActiveServices(array_values($this->portionObjectIds));
			$this->portionReadAt = $this->getTime();
		}

		return $this->portionServices[$objectId] ?? [];
	}

	/**
	 * @param BaseObject[] $objects
	 */
	private function startPortion(array $objects): void
	{
		$this->portionObjectIds = [];
		foreach ($objects as $object)
		{
			$objectId = (int)$object->getId();
			$this->portionObjectIds[$objectId] = $objectId;
		}
		$this->portionServices = null;
	}

	/**
	 * The object is gone over: a read of the sessions made again for the portion leaves it out.
	 */
	private function leavePortion(int $objectId): void
	{
		unset($this->portionObjectIds[$objectId]);
	}

	/**
	 * @param \Closure $mayStartDrop `fn(): bool`, asked before every drop of the document server
	 * @param bool $isInterrupted set when the time ran out with sessions of the object not gone over yet
	 * @return bool false when a drop the server did not take left a session open
	 */
	private function terminate(BaseObject $object, \Closure $mayStartDrop, bool &$isInterrupted): bool
	{
		$isComplete = true;
		foreach ($this->createTerminationServices($object) as $sessionTerminationService)
		{
			if (!$sessionTerminationService instanceof OnlyOfficeSessionTerminationService)
			{
				$sessionTerminationService->terminateSessionsWithInsufficientRights();

				continue;
			}

			// the record of a session the server did not drop is what the next pass finds it by
			$sessionTerminationService->keepSessionsOnFailedDrop();
			$sessionTerminationService->limitDropsBy($mayStartDrop);
			$sessionTerminationService->terminateSessionsWithInsufficientRights();
			if ($sessionTerminationService->hasSessionsLeftOpen())
			{
				$isComplete = false;
			}
			if ($sessionTerminationService->wasInterrupted())
			{
				$isInterrupted = true;
			}
		}

		return $isComplete;
	}

	/**
	 * The object and the documents inside it from the cursor on, a depth after another and by id at a depth;
	 * the object itself is the depth 0, and the documents moved since the round started come last. The documents
	 * are read a portion at a time, and a portion is read only when the pass lets it: the generator returns false
	 * when it stops for that, true when it has gone through.
	 *
	 * @param bool $isNewRound the object itself is gone over whatever the cursor
	 * @param \Closure $mayRead `fn(): bool`, asked before every portion
	 * @return \Generator<array{0: int, 1: int}, BaseObject, mixed, bool> keyed by the depth and the id of the row
	 */
	private function walkObjects(
		BaseObject $object,
		int $depth,
		int $afterId,
		bool $isNewRound,
		int $roundStartedAt,
		\Closure $mayRead,
	): \Generator
	{
		if ($depth === 0)
		{
			$objectId = (int)$object->getId();
			if ($isNewRound || $objectId > $afterId)
			{
				$this->startPortion([$object]);
				yield [0, $objectId] => $object;
			}
			$afterId = 0;
		}
		if (!$object instanceof Folder)
		{
			return true;
		}

		$portionSize = $this->getPortionSize();
		$isDepthDone = $depth === 0;
		while (true)
		{
			if ($isDepthDone)
			{
				if ($depth === RightsRevokeTerminationCursor::MOVED)
				{
					return true;
				}
				// a probe of one entry of the index; a pass makes one more of them than the portions it reads at most
				$depth = $this->findNextDepth($object, $depth) ?? RightsRevokeTerminationCursor::MOVED;
				$afterId = 0;
			}

			if (!$mayRead())
			{
				return false;
			}
			$descendants = $depth === RightsRevokeTerminationCursor::MOVED
				? $this->findMovedDocumentsInside($object, $roundStartedAt, $afterId, $portionSize)
				: $this->findDocumentsInside($object, $depth, $afterId, $portionSize)
			;
			$realObjects = $this->resolveRealObjects($descendants);
			$this->startPortion($realObjects);
			foreach ($realObjects as $id => $realObject)
			{
				yield [$depth, $id] => $realObject;
			}

			$isDepthDone = count($descendants) < $portionSize;
			$lastDescendant = end($descendants);
			if ($lastDescendant instanceof BaseObject)
			{
				$afterId = (int)$lastDescendant->getId();
			}
		}
	}

	/**
	 * The originals of the links of a portion are read at once, and an original found twice in the portion is gone
	 * over once; a link whose original is gone is left out.
	 *
	 * @param BaseObject[] $descendants
	 * @return array<int, BaseObject> the originals by the id of the first row of the portion leading to each
	 */
	private function resolveRealObjects(array $descendants): array
	{
		$realObjectIds = [];
		foreach ($descendants as $descendant)
		{
			if ($descendant->isLink())
			{
				$realObjectIds[(int)$descendant->getRealObjectId()] = (int)$descendant->getRealObjectId();
			}
		}

		$realObjects = [];
		if ($realObjectIds)
		{
			foreach ($this->loadRealObjects(array_values($realObjectIds)) as $realObject)
			{
				$realObjects[(int)$realObject->getId()] = $realObject;
			}
		}

		$objects = [];
		$seen = [];
		foreach ($descendants as $descendant)
		{
			$realObject = $descendant;
			if ($descendant->isLink())
			{
				$realObject = $realObjects[(int)$descendant->getRealObjectId()] ?? null;
				if (!$realObject instanceof BaseObject)
				{
					continue;
				}
				$descendant->primeRealObject($realObject);
			}

			$realObjectId = (int)$realObject->getId();
			if (!isset($seen[$realObjectId]))
			{
				$seen[$realObjectId] = true;
				$objects[(int)$descendant->getId()] = $realObject;
			}
		}

		return $objects;
	}
}
