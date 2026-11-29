<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Rights;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\OnlyOffice\Service\OnlyOfficeSessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationServiceFactory;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Infrastructure\Agent\RightsRevokeSessionTerminationAgent;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;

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
	 * Goes over the object and the documents inside it in the order of their ids, from the cursor on.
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
		$resumeAfterId = $isContinuation ? $from->resumeAfterId : 0;
		$hasFailures = $isContinuation && $from->hasFailures;

		$objects = $this->collectObjects($object);
		$deadline = $this->getTime() + $timeBudget;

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

		$lastId = null;
		foreach ($objects as $id => $item)
		{
			if ($isContinuation && $id <= $resumeAfterId)
			{
				continue;
			}

			// the first object is gone over whatever the time, so that every pass moves on
			if ($lastId !== null && $this->getTime() >= $deadline)
			{
				return new RightsRevokeTerminationCursor($lastId, $hasFailures, true);
			}

			$isInterrupted = false;
			if (!$this->terminate($item, $mayStartDrop, $isInterrupted))
			{
				$hasFailures = true;
			}
			if ($isInterrupted)
			{
				// the next pass starts with this very object: the sessions it has not ended yet are found again
				return new RightsRevokeTerminationCursor($id - 1, $hasFailures, true);
			}
			$lastId = $id;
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
	 * @return SessionTerminationService[]
	 */
	protected function createTerminationServices(BaseObject $object): array
	{
		return (new SessionTerminationServiceFactory($object))->createAll();
	}

	protected function getTime(): float
	{
		return microtime(true);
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
	 * @return array<int, BaseObject> the object and the documents inside it, by id in ascending order
	 */
	private function collectObjects(BaseObject $object): array
	{
		$objects = [(int)$object->getId() => $object];
		if ($object instanceof Folder)
		{
			foreach ($this->findBoardsInside($object) as $board)
			{
				$objects[(int)$board->getId()] = $board;
			}
		}
		ksort($objects);

		return $objects;
	}

	/**
	 * The subtree is walked without the rights of the operator: a file he may not read is still edited by
	 * those who reach it through the folder, and nothing found here goes back to him.
	 *
	 * @return BaseObject[]
	 */
	private function findBoardsInside(Folder $folder): array
	{
		$boards = [];
		$descendants = $folder->getDescendants(Driver::getInstance()->getFakeSecurityContext(), [
			'filter' => [
				'=TYPE' => ObjectTable::TYPE_FILE,
				'@TYPE_FILE' => [TypeFile::FLIPCHART, TypeFile::DOCUMENT, TypeFile::PDF],
			],
		]);
		foreach ($descendants as $descendant)
		{
			$realObject = $descendant->getRealObject();
			if ($realObject instanceof BaseObject)
			{
				$boards[] = $realObject;
			}
		}

		return $boards;
	}
}
