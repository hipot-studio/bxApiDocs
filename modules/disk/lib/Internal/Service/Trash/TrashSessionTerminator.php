<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Trash;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\OnlyOffice\Service\OnlyOfficeSessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Infrastructure\Agent\TrashSessionTerminationAgent;
use Bitrix\Disk\Infrastructure\Agent\TrashSessionTerminationEditorsAgent;
use Bitrix\Disk\Infrastructure\Agent\TrashSessionTerminationJobAgent;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeTerminationCursor;
use Bitrix\Disk\Internal\Service\SessionTermination\SubtreeSessionTerminator;
use Bitrix\Disk\Internal\Repository\TrashDeletionRunRepository;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;

/**
 * Ends every session of editing of an object sent to the trash can and of the documents deleted with it. The trash
 * keeps the rights of the owner and of the editors, so a check of the rights finds none of their sessions: an editor
 * opened before the deletion would go on taking edits of a document nobody sees any more.
 *
 * The documents deleted with a folder are walked by themselves, not through links: a link deleted with the folder
 * leads to an original which lives on, whose sessions are none of the deletion's business. Nothing in the trash
 * moves, so a round reads no documents moved since it started. An object restored before a pass is not gone over at
 * all: a session opened after the restore belongs to the live document. A session opened on a portion after its
 * sessions have been read is opened on a document in the trash, which the editors do not open.
 *
 * How the subtree is gone over - passes bounded in time, portions, the documents being edited first - is told by
 * {@see SubtreeSessionTerminator}.
 */
class TrashSessionTerminator extends SubtreeSessionTerminator
{
	/**
	 * Objects of a job asked of by one query - the sessions of its files, the keys being edited in its folders - and
	 * kept in the name of one agent of the job.
	 */
	public const JOB_PORTION_SIZE = 500;

	/**
	 * Seconds given, once the budget of a pass of a job has run out, to the documents being edited in the folders it
	 * did not get to: they stop taking edits now, while the agent of the job walks their folders later.
	 */
	public const EDITED_OF_LEFT_TIME_BUDGET = 5;

	/**
	 * Seconds the lookups of the documents being edited in the folders a restore left in the trash, not reached by
	 * the first pass, may take, apart from the budget of ending them: the folders not looked up go to agents looking
	 * them up at once, see TrashSessionTerminationEditorsAgent.
	 */
	public const LEFT_EDITORS_LOOKUP_TIME_BUDGET = 10;

	/**
	 * Objects of a job its agent reads at once: a pass of the agent which runs out of time on the first of them reads
	 * no more, so that a slow server does not make every run read every object left.
	 */
	public const AGENT_PASS_PORTION_SIZE = 20;

	/**
	 * The objects deleted in the request whose job has not run yet, by id. The terminator is one per process, see
	 * ServiceLocator, so the deletions of a request share a job: a mass deletion is one job, not a job per object.
	 *
	 * @var array<int, BaseObject>
	 */
	private array $pending = [];

	/**
	 * The files whose editing a callback of OnlyOffice ends in the request, by id, see self::scheduleEditingFor().
	 *
	 * @var array<int, File>
	 */
	private array $pendingEditing = [];

	/**
	 * The pass running now ends the editing of OnlyOffice alone, see self::scheduleEditingFor().
	 */
	private bool $isEditingOnly = false;

	/**
	 * The deletions of the objects pending by id: the run of the deletion of each, see self::takeDeletionRunOf().
	 *
	 * @var array<int, int>
	 */
	private array $pendingRuns = [];

	/**
	 * The documents being edited by the id of the folder of the job holding them, looked for once for every folder of
	 * the job; null out of the passes of a job.
	 *
	 * @var array<int, BaseObject[]>|null
	 */
	private ?array $editedOfJob = null;

	/**
	 * Ends the sessions of the object after the response has been sent, in one job with the other objects deleted in
	 * the request, see self::terminatePending().
	 *
	 * A file with no session is not gone over - the sessions of the files of the job are looked for by a query per
	 * portion - so that a deletion of hundreds of files nobody edits writes no agent. A folder is always gone over:
	 * its subtree is not looked into before the pass.
	 *
	 * A link sent to the trash is left alone: its original lives on.
	 *
	 * @param int $deletedBy a part of the contract of scheduling shared with the revoke of rights, unused by the pass
	 * @param int|null $run the run of the deletion taken in its transaction, see self::takeDeletionRunOf(); null to
	 *     take it now, and to put nothing when it is not taken
	 */
	public function scheduleFor(BaseObject $object, int $deletedBy, ?int $run = null): void
	{
		$objectId = (int)$object->getId();
		if ($objectId <= 0 || $object->isLink())
		{
			return;
		}

		if ($run === null)
		{
			try
			{
				$run = $this->takeDeletionRunApart($objectId);
			}
			catch (\Throwable $exception)
			{
				// no run of an unknown order: it may come before that of an earlier deletion and lose its cursor
				$this->logFailure($exception);

				return;
			}
		}
		$hasJob = $this->pending !== [];
		$this->pending[$objectId] = $object;
		$this->pendingRuns[$objectId] = $run;
		if ($hasJob)
		{
			return;
		}

		Application::getInstance()->addBackgroundJob(
			function (): void {
				$this->terminatePending();
			},
			[],
			self::JOB_PRIORITY,
		);
	}

	/**
	 * Tells whether the termination of the object is not over yet: its job has not run in this process, or an agent
	 * of the object or of a job holding it is put. The one place to ask it: a change of how the work is handed to the
	 * agents is told here.
	 */
	public function isPendingFor(int $objectId): bool
	{
		return isset($this->pending[$objectId])
			|| TrashSessionTerminationAgent::hasAgentsOf($objectId)
			|| TrashSessionTerminationJobAgent::hasAgentsOf($objectId)
		;
	}

	/**
	 * Hands the objects a restore leaves in the trash as roots of their own, while the termination of the folders it
	 * brings back is not over, to an agent of a job (Bitrix24 task 798626). They go by their ids: no model of them is
	 * kept in the process, and one agent holds a portion of them, see TrashSessionTerminationJobAgent, not an agent
	 * per object. The agent is put first, as a safeguard going on shortly should the process die; the objects are
	 * gone over right after the response as by the first pass of a deletion, see self::goOverLeftInTrash(), and what
	 * the pass leaves goes to the agent of the job.
	 *
	 * A file with no session is left out: the sessions of the files are looked for by a query per portion.
	 *
	 * @param int[] $folderIds
	 * @param int[] $fileIds
	 */
	public function handOverLeftInTrash(array $folderIds, array $fileIds): void
	{
		$fileIds = array_values(array_unique(array_map('intval', $fileIds)));
		$fileIdsWithSessions = [];
		foreach (array_chunk($fileIds, self::JOB_PORTION_SIZE) as $portion)
		{
			foreach ($this->findActiveServices($portion) as $fileId => $services)
			{
				if (!empty($services))
				{
					$fileIdsWithSessions[] = (int)$fileId;
				}
			}
		}
		$folderIds = array_values(array_unique(array_filter(
			array_map('intval', $folderIds),
			static fn(int $id): bool => $id > 0,
		)));
		// the files first: each of them is an editor itself, ended by a drop
		$objectIds = array_values(array_unique([...$fileIdsWithSessions, ...$folderIds]));
		if ($objectIds === [])
		{
			return;
		}

		try
		{
			$runs = $this->takeRunsOfLeftInTrash($objectIds);
		}
		catch (\Throwable $exception)
		{
			// no run of an unknown order: it may come before that of an earlier deletion and lose its cursor
			$this->logFailure($exception);

			return;
		}
		$agentIds = $this->scheduleJobGoingOnShortly($runs);
		Application::getInstance()->addBackgroundJob(
			function () use ($runs, $folderIds, $agentIds): void {
				$this->settleJob($agentIds, $this->goOverLeftInTrash($runs, $folderIds));
			},
			[],
			self::JOB_PRIORITY,
		);
	}

	/**
	 * The runs of the objects a restore leaves in the trash, taken in one transaction: each one after the run of the
	 * last deletion of its object, so the cursor of the job is later than that of the pass the restore stopped, and a
	 * deletion of one of them after the restore takes a later run still and takes it over.
	 *
	 * @param int[] $objectIds
	 * @return array<int, int>
	 */
	protected function takeRunsOfLeftInTrash(array $objectIds): array
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$runs = [];
			foreach ($objectIds as $objectId)
			{
				$this->lockRowOf($objectId);
				$runs[$objectId] = $this->takeNextRunOf($objectId);
			}
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
		$connection->commitTransaction();

		return $runs;
	}

	/**
	 * Ends the editing of OnlyOffice of a file in the trash after the response has been sent: a person came back to
	 * its key by an inactive editing session, which the termination of the deletion leaves alone. The viewing of a
	 * file in the trash is allowed, and the views opened before the deletion were ended by it, so the views and the
	 * sessions of the other engines are left alone (Bitrix24 task 798631).
	 *
	 * The pass is that of {@see scheduleFor()} over the file alone, with the same check of the trash when it runs. No
	 * agent is put before it, so that a pass ending everything takes no agent of the deletion away: the views it waits
	 * to drop are not gone over here. What the pass leaves open is handed to a new agent in place of any agent of the
	 * file: one in its round may have read the sessions before the return and end with its record taken away. The new
	 * agent goes over the file from the start a minute later, as the agent of a deletion does, the views included, so
	 * it covers what the replaced one would; it runs no later than the replaced one was due. A file deleted in the
	 * same request is gone over by the pass of the deletion.
	 *
	 * @param int $editedBy a part of the contract of scheduling shared with the revoke of rights, unused by the pass
	 */
	public function scheduleEditingFor(File $file, int $editedBy): void
	{
		$objectId = (int)$file->getId();
		if ($objectId <= 0 || $file->isLink())
		{
			return;
		}

		$hasJob = $this->pendingEditing !== [];
		$this->pendingEditing[$objectId] = $file;
		if ($hasJob)
		{
			return;
		}

		Application::getInstance()->addBackgroundJob(
			function (): void {
				$this->terminatePendingEditing();
			},
			[],
			self::JOB_PRIORITY,
		);
	}

	protected function terminateBy(SessionTerminationService $service): void
	{
		if (!$this->isEditingOnly)
		{
			$service->terminateAllSessions();

			return;
		}

		if ($service instanceof OnlyOfficeSessionTerminationService)
		{
			$service->terminateAllEditSessions();
		}
	}

	protected function walksTrash(): bool
	{
		return true;
	}

	/**
	 * The object is read afresh: a pass or an agent put while it was in the trash finds it restored or gone.
	 */
	protected function mayGoOn(BaseObject $object): bool
	{
		$fresh = $this->loadFreshObject((int)$object->getId());

		return $fresh instanceof BaseObject && $fresh->isDeleted();
	}

	/**
	 * A document restored after its portion was read belongs to the live document: it is read afresh, the files
	 * with sessions only, so that a file nobody edits costs no query.
	 */
	protected function mayTerminate(BaseObject $object): bool
	{
		return $this->mayGoOn($object);
	}

	protected function loadFreshObject(int $objectId): ?BaseObject
	{
		return BaseObject::loadById($objectId);
	}

	protected function scheduleRetry(int $objectId, RightsRevokeTerminationCursor $cursor, int $run): void
	{
		TrashSessionTerminationAgent::schedule($objectId, $cursor, $run);
	}

	protected function settleRetry(int $objectId, int $run, ?RightsRevokeTerminationCursor $cursor): void
	{
		TrashSessionTerminationAgent::settle($objectId, $run, $cursor);
	}

	/**
	 * A folder of a job is given the documents being edited looked for once for the whole job; any other pass looks
	 * for those of its folder.
	 */
	protected function findEditedDocumentsInside(Folder $folder, int $limit): array
	{
		if ($this->editedOfJob !== null)
		{
			return $this->editedOfJob[(int)$folder->getId()] ?? [];
		}

		return parent::findEditedDocumentsInside($folder, $limit);
	}

	/**
	 * The run of a deletion of the object, taken under the lock of its row: the lock lasts till the commit of the
	 * transaction open, the one the object is written to the trash can in, and a restore and another deletion of the
	 * object wait for it. The run is kept with the object in that transaction, one after the run of its last deletion
	 * ({@see TrashDeletionRunRepository}), so another deletion of the object gets a later one whatever the clock of the
	 * database says and wherever the earlier run is kept for its pass - in the job of a request not started yet as
	 * well. The deletion hands the run to self::scheduleFor() called after the commit.
	 *
	 * @throws \LogicException when no transaction is open to hold the lock
	 */
	public function takeDeletionRunOf(BaseObject $object): int
	{
		$objectId = (int)$object->getId();
		$this->lockRowOf($objectId);

		return $this->takeNextRunOf($objectId);
	}

	/**
	 * The run of a deletion of the object taken in a transaction of its own, for a pass with no write of the object to
	 * the trash can: the callback of an editor and the replacement of an agent. Taken within an open transaction, it
	 * holds the lock of the row till the commit of that one.
	 */
	protected function takeDeletionRunApart(int $objectId): int
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->lockRowOf($objectId);
			$run = $this->takeNextRunOf($objectId);
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
		$connection->commitTransaction();

		return $run;
	}

	/**
	 * The caller holds the lock of the row of the object, see self::lockRowOf().
	 */
	protected function takeNextRunOf(int $objectId): int
	{
		return (new TrashDeletionRunRepository())->takeNextOf($objectId);
	}

	/**
	 * @throws \LogicException when no transaction is open: the lock would be let go at once
	 */
	protected function lockRowOf(int $objectId): void
	{
		$connection = Application::getConnection();
		if (!(new AuditTransaction($connection))->hasOpenDatabaseTransaction())
		{
			throw new \LogicException('The row of an object is locked till the commit of a transaction only.');
		}

		$connection->query(
			'SELECT ID FROM ' . ObjectTable::getTableName() . ' WHERE ID = ' . $objectId . ' FOR UPDATE'
		)->fetch();
	}

	/**
	 * Goes on with a job its agent was put for: the objects still in the trash are gone over the way the job does,
	 * in the budget of a pass of an agent. The objects are read a portion after another, and a portion is not read
	 * once the budget has run out. The documents being edited in the folders left were ended by the first pass of
	 * the job, so the agent does not end them again outside of its budget.
	 *
	 * @param array<int, int> $runs the deletions of the objects of the job by id, see self::takeDeletionRunOf()
	 * @return array<int, int> the deletions of the objects left for the next run of the agent when the budget ran out
	 */
	public function goOnWithJob(array $runs): array
	{
		$deadline = $this->getTime() + self::AGENT_PASS_TIME_BUDGET;
		$objectIdsLeft = [];
		foreach (array_chunk(array_keys($runs), self::AGENT_PASS_PORTION_SIZE) as $index => $portion)
		{
			if ($objectIdsLeft !== [] || ($index > 0 && $this->getTime() >= $deadline))
			{
				array_push($objectIdsLeft, ...$portion);

				continue;
			}

			$objects = [];
			foreach ($this->loadJobObjects($portion) as $object)
			{
				$objects[(int)$object->getId()] = $object;
			}
			// only the first object of the run is gone over whatever the time, not the first of every portion
			$objectIdsLeft = $this->goOver($objects, $runs, $deadline, false, $index === 0);
		}

		return self::pickRuns($runs, $objectIdsLeft);
	}

	/**
	 * @param array<int, int> $runs by id
	 * @param int[] $objectIds
	 * @return array<int, int> the runs of the objects, in their order
	 */
	private static function pickRuns(array $runs, array $objectIds): array
	{
		$picked = [];
		foreach ($objectIds as $objectId)
		{
			$picked[$objectId] = $runs[$objectId];
		}

		return $picked;
	}

	protected function logFailure(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	/**
	 * @param int[] $ids
	 * @return BaseObject[]
	 */
	protected function loadJobObjects(array $ids): array
	{
		return $this->loadRealObjects($ids);
	}

	/**
	 * The agents of the objects put by their earlier deletions are taken away: a deletion after a restore goes over
	 * the object from the start, so the round of the earlier one is none of its business.
	 *
	 * @param int[] $objectIds
	 */
	protected function unscheduleEarlierDeletions(array $objectIds): void
	{
		TrashSessionTerminationAgent::unscheduleAll($objectIds);
	}

	/**
	 * @param array<int, int> $runs the deletions of the objects of the job by id
	 * @return int[] the ids of the agents of the job
	 */
	protected function scheduleJob(array $runs): array
	{
		return TrashSessionTerminationJobAgent::schedule($runs, TrashSessionTerminationJobAgent::RETRY_INTERVAL);
	}

	/**
	 * @param array<int, int> $runs the deletions of the objects by id
	 * @return int[] the ids of the agents of the job
	 */
	protected function scheduleJobGoingOnShortly(array $runs): array
	{
		return TrashSessionTerminationJobAgent::schedule($runs, TrashSessionTerminationJobAgent::CONTINUATION_INTERVAL);
	}

	/**
	 * The agents of the job are taken away; the objects left when the budget ran out are handed to a new agent of the
	 * job going on with them shortly.
	 *
	 * @param int[] $agentIds
	 * @param array<int, int> $runsLeft the deletions of the objects left by id
	 */
	protected function settleJob(array $agentIds, array $runsLeft): void
	{
		TrashSessionTerminationJobAgent::handOver($agentIds, $runsLeft);
	}

	/**
	 * The passes of the job share the budget of a first pass, as in self::terminatePending().
	 */
	private function terminatePendingEditing(): void
	{
		$files = $this->pendingEditing;
		$this->pendingEditing = [];

		$deadline = $this->getTime() + self::FIRST_PASS_TIME_BUDGET;
		$isFirst = true;
		foreach ($files as $objectId => $file)
		{
			if (isset($this->pending[$objectId]))
			{
				continue;
			}
			$timeLeft = $deadline - $this->getTime();
			if (!$isFirst && $timeLeft <= 0)
			{
				$this->replaceRetry($objectId);

				continue;
			}
			$isFirst = false;

			$this->isEditingOnly = true;
			try
			{
				$cursor = $this->terminateAll($file, null, max(0, (int)ceil($timeLeft)));
			}
			finally
			{
				$this->isEditingOnly = false;
			}
			// an agent of the file may have read its sessions before the return: what is left open is not left to it
			if ($cursor !== null)
			{
				$this->replaceRetry($objectId);
			}
		}
	}

	/**
	 * Puts a round over the file from the start a minute later in place of any agent of the file, no later than the
	 * replaced one would have run. The object itself is the depth 0, and no object has the id 0, as in
	 * self::terminatePending().
	 *
	 * The new agent takes a run of the file, later than that of any deletion of it, so the pass of the deletion
	 * settling with nothing it has read left open leaves it. A run not taken puts no agent: an agent of an unknown
	 * order may come before that of the deletion and be taken away by its pass.
	 */
	private function replaceRetry(int $objectId): void
	{
		try
		{
			$run = $this->takeDeletionRunApart($objectId);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception);

			return;
		}

		TrashSessionTerminationAgent::replace(
			$objectId,
			new RightsRevokeTerminationCursor(0, false, true, 0, $this->getRoundStartTime()),
			$run,
		);
	}

	/**
	 * The job has one agent with the list of its objects, put before the first pass as a safeguard: should the
	 * process die in the middle of a pass, the agent goes over the objects anyway. The agents of the objects put by
	 * their earlier deletions are found by one query, and a pass with nothing left open writes no agent at all, so
	 * that a mass deletion costs a few queries of the agents, not a few per object (Bitrix24 task 798630).
	 *
	 * What a pass leaves open - a drop the server did not take, the time running out in the middle of the object -
	 * goes to an agent of the object carrying the deletion of the object, in place of any agent of the object: one put
	 * by the pass of an earlier deletion after its agents were taken away is replaced too. The passes of the job
	 * share the budget of a first pass, so that a mass deletion with the document server away does not keep the worker
	 * for a timeout per object: the objects left when it runs out go to the agent of the job, which goes on with them
	 * shortly.
	 */
	private function terminatePending(): void
	{
		$objects = $this->pending;
		$runs = $this->pendingRuns;
		$this->pending = [];
		$this->pendingRuns = [];

		$fileIds = [];
		foreach ($objects as $objectId => $object)
		{
			if (!$object instanceof Folder)
			{
				$fileIds[] = $objectId;
			}
		}
		$activeServices = [];
		foreach (array_chunk($fileIds, self::JOB_PORTION_SIZE) as $portion)
		{
			$activeServices += $this->findActiveServices($portion);
		}
		$objects = array_filter(
			$objects,
			static fn(BaseObject $object, int $objectId): bool =>
				$object instanceof Folder || !empty($activeServices[$objectId]),
			ARRAY_FILTER_USE_BOTH,
		);
		if ($objects === [])
		{
			return;
		}

		$objectIds = array_keys($objects);
		$runs = self::pickRuns($runs, $objectIds);
		// the agent of the job first: a process dying in between leaves the objects with an agent either way
		$agentIds = $this->scheduleJob($runs);
		$this->unscheduleEarlierDeletions($objectIds);
		$objectIdsLeft = $this->goOver($objects, $runs, $this->getTime() + self::FIRST_PASS_TIME_BUDGET, true, true);
		$this->settleJob($agentIds, self::pickRuns($runs, $objectIdsLeft));
	}

	/**
	 * Goes over the objects of a job in the budget shared by their passes; the first object is gone over whatever
	 * the time, so that every job moves on. The documents being edited in the folders of the job are looked for by
	 * one query before the passes; those of the folders left when the budget ran out are ended right after by the
	 * first pass, in a budget of their own, so that the agent of the job going on with one object a pass keeps no
	 * editor open.
	 *
	 * A failure on an object does not hold the others back: the object goes to an agent of its own, the way the
	 * deletion of one object goes on.
	 *
	 * @param array<int, BaseObject> $objects by id
	 * @param array<int, int> $runs the deletions of the objects by id
	 * @param bool $endsEditedOfLeft whether the documents being edited in the folders left are ended
	 * @param bool $goesOverFirst whether the first object is gone over whatever the time
	 * @return int[] the objects not gone over when the budget ran out
	 */
	private function goOver(
		array $objects,
		array $runs,
		float $deadline,
		bool $endsEditedOfLeft,
		bool $goesOverFirst,
	): array
	{
		if ($objects === [])
		{
			return [];
		}

		$this->editedOfJob = $this->findEditedDocumentsOfJob($objects);
		$objectIdsLeft = [];
		try
		{
			$isFirst = true;
			foreach ($objects as $objectId => $object)
			{
				$timeLeft = $deadline - $this->getTime();
				if (!($isFirst && $goesOverFirst) && $timeLeft <= 0)
				{
					$objectIdsLeft[] = $objectId;

					continue;
				}
				$isFirst = false;

				try
				{
					$cursor = $this->terminateAll($object, null, max(0, (int)ceil($timeLeft)));
				}
				catch (\Throwable $exception)
				{
					$this->logFailure($exception);
					// a new round over the whole subtree: the pass may have broken before its drops left any waiting
					$cursor = new RightsRevokeTerminationCursor(0, false, false);
				}
				if ($cursor !== null)
				{
					$this->scheduleRetry($objectId, $cursor, $runs[$objectId]);
				}
			}
			if (!$endsEditedOfLeft)
			{
				return $objectIdsLeft;
			}

			$editedOfLeft = [];
			foreach ($objectIdsLeft as $objectId)
			{
				foreach ($this->editedOfJob[$objectId] ?? [] as $document)
				{
					$editedOfLeft[(int)$document->getId()] = $document;
				}
			}
			if ($editedOfLeft !== [])
			{
				$this->terminateDocuments(
					array_values($editedOfLeft),
					$this->getTime() + self::EDITED_OF_LEFT_TIME_BUDGET,
				);
			}
		}
		finally
		{
			$this->editedOfJob = null;
		}

		return $objectIdsLeft;
	}

	/**
	 * @param array<int, BaseObject> $objects by id
	 * @return array<int, BaseObject[]> the documents being edited by the id of the folder holding them; a portion of
	 *     the documents at most for the whole job, the walks find the rest
	 */
	private function findEditedDocumentsOfJob(array $objects): array
	{
		$folderIds = array_keys(array_filter(
			$objects,
			static fn(BaseObject $object): bool => $object instanceof Folder,
		));
		$limit = $this->getPortionSize();
		$idsByFolder = [];
		foreach (array_chunk($folderIds, self::JOB_PORTION_SIZE) as $portion)
		{
			if ($limit <= 0)
			{
				break;
			}
			foreach ($this->findEditedDocumentIdsInside($portion, $limit) as $folderId => $ids)
			{
				$idsByFolder[$folderId] = $ids;
				$limit -= count($ids);
			}
		}
		if ($idsByFolder === [])
		{
			return [];
		}

		$documents = [];
		$documentIds = array_values(array_unique(array_merge(...array_values($idsByFolder))));
		foreach ($this->loadRealObjects($documentIds) as $document)
		{
			$documents[(int)$document->getId()] = $document;
		}
		$edited = [];
		foreach ($idsByFolder as $folderId => $ids)
		{
			foreach ($ids as $id)
			{
				if (isset($documents[$id]))
				{
					$edited[$folderId][] = $documents[$id];
				}
			}
		}

		return $edited;
	}
	/**
	 * The first pass of the objects a restore left in the trash: in the budget of a first pass, read a portion after
	 * another, a portion not read once the budget has run out. The editors of what the budget did not reach - the
	 * files and the documents being edited in the folders, of the portion read and of those not read - are ended at
	 * once in a budget of their own, so that an editor open on a document in the trash does not wait for the agent.
	 *
	 * @param array<int, int> $runs the deletions of the objects by id, the files first
	 * @param int[] $folderIds
	 * @return array<int, int> the deletions of the objects not gone over when the budget ran out
	 */
	private function goOverLeftInTrash(array $runs, array $folderIds): array
	{
		$objectIds = array_keys($runs);
		$deadline = $this->getTime() + self::FIRST_PASS_TIME_BUDGET;
		$objectIdsLeft = [];
		foreach (array_chunk($objectIds, self::AGENT_PASS_PORTION_SIZE) as $index => $portion)
		{
			if ($objectIdsLeft !== [] || ($index > 0 && $this->getTime() >= $deadline))
			{
				array_push($objectIdsLeft, ...$portion);

				continue;
			}

			$loaded = [];
			foreach ($this->loadJobObjects($portion) as $object)
			{
				$loaded[(int)$object->getId()] = $object;
			}
			// in the order handed over, the files first; those gone from the database are left out
			$objects = array_filter(array_replace(array_fill_keys($portion, null), $loaded));
			// the documents being edited in the folders left of the portion are ended by the pass itself
			$objectIdsLeft = $this->goOver($objects, $runs, $deadline, true, $index === 0);
		}

		$isFolder = array_flip($folderIds);
		$folderIdsNotLookedUp = $this->terminateEditorsLeft(
			array_values(array_filter($objectIdsLeft, static fn(int $id): bool => !isset($isFolder[$id]))),
			array_values(array_filter($objectIdsLeft, static fn(int $id): bool => isset($isFolder[$id]))),
		);
		if ($folderIdsNotLookedUp !== [])
		{
			// not a minute later with the agent of the job walking the folders one after another
			$this->scheduleLeftEditorsLookup($folderIdsNotLookedUp);
		}

		return self::pickRuns($runs, $objectIdsLeft);
	}

	/**
	 * Ends the editors of the folders a restore left in the trash which the pass right after the response did not
	 * get to look up, for an agent put by the pass: in the budgets of the pass, once, the agent of the job walks the
	 * rest of the folders anyway.
	 *
	 * @param int[] $folderIds
	 */
	public function terminateEditorsLeftInTrash(array $folderIds): void
	{
		$this->terminateEditorsLeft([], array_values(array_unique(array_map('intval', $folderIds))));
	}

	/**
	 * @param int[] $folderIds the folders whose editors are to be looked up at once
	 */
	protected function scheduleLeftEditorsLookup(array $folderIds): void
	{
		TrashSessionTerminationEditorsAgent::schedule($folderIds);
	}

	/**
	 * The editors are ended in a budget of their own, which starts once there are documents to end, so that lookups
	 * finding none take nothing of it; the lookups have a budget of their own, so that folders with no editor do not
	 * keep the worker for a lookup per portion of them. The files left go by portions, then the documents being
	 * edited in the folders left - read before the pass or not - looked for again by portions, as the lookup before
	 * the pass takes a portion of them at most for all the folders. A folder is asked again while it gives documents
	 * not tried yet, so that a drop the server refuses does not take the budget.
	 *
	 * @param int[] $fileIds the files left, with sessions
	 * @param int[] $folderIds the folders left
	 * @return int[] the folders not looked up whole when a budget ran out: the portion it ran out in and those after
	 */
	private function terminateEditorsLeft(array $fileIds, array $folderIds): array
	{
		$deadline = null;
		$lookupDeadline = $this->getTime() + self::LEFT_EDITORS_LOOKUP_TIME_BUDGET;
		$triedIds = [];
		foreach (array_chunk($fileIds, $this->getPortionSize()) as $portion)
		{
			if ($deadline !== null && $this->getTime() >= $deadline)
			{
				return $folderIds;
			}
			$triedIds += array_fill_keys($portion, true);
			$this->terminateDocumentsById($portion, $deadline);
		}
		foreach (array_chunk($folderIds, self::JOB_PORTION_SIZE) as $index => $portion)
		{
			while (true)
			{
				$now = $this->getTime();
				if (($deadline !== null && $now >= $deadline) || $now >= $lookupDeadline)
				{
					return array_slice($folderIds, $index * self::JOB_PORTION_SIZE);
				}
				$foundIds = $this->findEditedDocumentIdsInside($portion, $this->getPortionSize());
				$newIds = array_values(array_diff(
					array_unique(array_merge([], ...array_values($foundIds))),
					array_keys($triedIds),
				));
				if ($newIds === [])
				{
					break;
				}
				$triedIds += array_fill_keys($newIds, true);
				$this->terminateDocumentsById($newIds, $deadline);
			}
		}

		return [];
	}

	/**
	 * @param int[] $documentIds
	 * @param float|null $deadline the end of the budget, started here by the first documents to end
	 */
	private function terminateDocumentsById(array $documentIds, ?float &$deadline): void
	{
		$documents = $this->loadRealObjects($documentIds);
		if ($documents === [])
		{
			return;
		}

		$deadline ??= $this->getTime() + self::EDITED_OF_LEFT_TIME_BUDGET;
		$this->terminateDocuments($documents, $deadline);
	}
}
