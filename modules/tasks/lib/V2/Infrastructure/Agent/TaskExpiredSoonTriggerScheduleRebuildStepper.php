<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;
use Bitrix\Tasks\Integration\Bizproc\Document;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service\ExpiredSoonTriggerScheduleService;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\TaskExpiredSoonTrigger;
use Bitrix\Tasks\V2\Internal\Model\ExpiredSoonTriggerScheduleTable;

/**
 * Brings the schedule of the tasks a portal already has in line with a template that has just changed its
 * trigger nodes (ALG-03).
 *
 * One stepper serves the whole portal, because a stepper keeps its state under its class name and not under
 * the arguments it was started with: a copy per template and node is not a thing that can exist. So the
 * pairs of a template and a node wait in one queue, and a portion moves the pair standing at its head.
 *
 * Every pair walks the same two phases. Cleanup takes away the rows the pair has, and only a pair without
 * rows is filled again from what the registry of bizproc holds at that very moment. A node that is gone, a
 * node that turned into another type, a deactivated and a deleted template need no branch of their own:
 * after the cleanup the registry describes nothing, so nothing is built.
 *
 * Every pair also carries a revision. The handler of the event raises it and drops the progress of the pair,
 * therefore repeated saves of one template collapse into the single rebuild the last of them asks for, and a
 * save that arrives while a portion is running sends the pair back to cleanup - the rows of the settings that
 * were true for a moment are taken away before the last ones are materialized.
 *
 * The queue is its own record and not the progress state of the base class: the agent rewrites that state
 * outside any lock, which would drop the pairs added while a portion was running.
 */
final class TaskExpiredSoonTriggerScheduleRebuildStepper extends Stepper
{
	protected static $moduleId = 'tasks';

	private const QUEUE_CATEGORY = 'tasks.expired_soon_trigger_rebuild';
	private const QUEUE_NAME = 'queue';

	private const QUEUE_LOCK = 'tasks_expired_soon_trigger_rebuild_queue';
	private const QUEUE_LOCK_TIMEOUT = 5;

	/** The queue is put together in a background job, where a refusal of the lock is worth asking again. */
	private const ENQUEUE_LOCK_ATTEMPTS = 3;

	private const BATCH_SIZE_OPTION = 'b_task_expired_soon_trigger_rebuild_batch_size';
	private const DEFAULT_BATCH_SIZE = 500;

	/** The mass work of the first portion waits for the request that saved the template to be long over. */
	private const AGENT_DELAY = 60;

	private const PHASE_CLEANUP = 'cleanup';
	private const PHASE_POPULATE = 'populate';

	/** The deadline of the cursor travels through the queue as a string of this format and never as an object. */
	private const CURSOR_DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * A task in one of these states raises nothing, therefore it waits for nothing either (AC-010).
	 *
	 * @see ExpiredSoonTriggerScheduleService the same states decide the schedule of a single task
	 */
	private const FINAL_STATUSES = [
		Status::SUPPOSEDLY_COMPLETED,
		Status::COMPLETED,
		Status::DEFERRED,
	];

	/**
	 * Puts every pair a template change has touched into the queue and keeps the agent that drains it on the
	 * portal.
	 *
	 * The revision of a pair is raised and its progress is dropped even when the node was written again with
	 * the very same settings: what the rows of the pair have to look like is answered by the registry when the
	 * pair is filled, and never by the payload of the event.
	 *
	 * The agent record is recreated rather than reused: a finishing run deletes its record by id after
	 * execAgent() returns, so reusing a record found by name could leave the new pairs without an agent.
	 *
	 * @param list<string> $triggerNames names of the nodes of the template, however they changed
	 */
	public static function enqueue(int $templateId, array $triggerNames): void
	{
		if ($templateId <= 0 || $triggerNames === [])
		{
			return;
		}

		if (!self::lockQueueForEnqueue())
		{
			LogFacade::handle(
				'TaskExpiredSoonTriggerScheduleRebuildStepper: the rebuild queue stayed busy, the nodes of '
				. 'template ' . $templateId . ' keep the schedule of their previous settings',
			);

			return;
		}

		try
		{
			$queue = self::loadQueue();
			$enqueued = self::withEnqueuedPairs($queue, $templateId, $triggerNames);

			if ($enqueued === $queue)
			{
				// every valid name raises a revision, so only a call without one lands here: nothing was queued
				return;
			}

			self::saveQueue($enqueued);
			self::recreateAgent();
		}
		finally
		{
			self::unlockQueue();
		}
	}

	/**
	 * Replaces the agent record with a new one under a new id, so the DELETE or UPDATE of a run that is
	 * finishing right now addresses the old id and cannot take the queue's agent away.
	 *
	 * Runs under the queue lock: execute() decides to finish while holding it, and concurrent enqueues cannot
	 * race each other into duplicate records.
	 *
	 * The new record may start while the old run is still in its portion, so two portions can overlap. That
	 * is tolerated: portions are claimed and applied under the lock against the revision, and both phases
	 * are repeatable, so the worst case is a portion done twice.
	 */
	private static function recreateAgent(): void
	{
		foreach ([self::class, '\\' . self::class] as $className)
		{
			\CAgent::RemoveAgent($className . '::execAgent();', self::getModuleId());
		}

		self::bindClass(self::class, self::getModuleId(), self::AGENT_DELAY);
	}

	/**
	 * @param array $option progress state of the base class: the queue is kept out of it on purpose, so a
	 *     portion writes nothing here
	 */
	public function execute(array &$option): bool
	{
		if (!self::lockQueue())
		{
			// the queue is held by a portion of another hit or by a template being saved: waiting for the
			// next run costs nothing, while finishing here would take the agent away with work left
			return self::CONTINUE_EXECUTION;
		}

		try
		{
			$claim = self::claimPortion();
		}
		finally
		{
			self::unlockQueue();
		}

		if ($claim === null)
		{
			return self::FINISH_EXECUTION;
		}

		[$cursor, $isPhaseOver] = $this->runPortion($claim);

		return $this->completePortion($claim, $cursor, $isPhaseOver);
	}

	/**
	 * The pair standing at the head of the queue, together with the revision the portion answers for, or null
	 * while the portal has nothing to rebuild.
	 *
	 * Each phase walks its own table and keeps the cursor its own order needs, so the cursor of the pair is
	 * read the way the phase it belongs to writes it.
	 *
	 * @return array{
	 *     key: string,
	 *     templateId: int,
	 *     triggerName: string,
	 *     revision: int,
	 *     phase: string,
	 *     cursor: int|array{deadline: string, deadlineCounted: int, id: int}|null,
	 * }|null
	 */
	private static function claimPortion(): ?array
	{
		$queue = self::loadQueue();

		$key = array_key_first($queue);
		if ($key === null)
		{
			return null;
		}

		$entry = $queue[$key];
		$phase = ($entry['phase'] ?? '') === self::PHASE_POPULATE ? self::PHASE_POPULATE : self::PHASE_CLEANUP;

		return [
			'key' => (string)$key,
			'templateId' => (int)($entry['templateId'] ?? 0),
			'triggerName' => (string)($entry['triggerName'] ?? ''),
			'revision' => (int)($entry['revision'] ?? 0),
			'phase' => $phase,
			'cursor' => $phase === self::PHASE_POPULATE
				? self::readTaskCursor($entry['cursor'] ?? null)
				: (int)($entry['cursor'] ?? 0),
		];
	}

	/**
	 * @param array{key: string, templateId: int, triggerName: string, revision: int, phase: string,
	 *     cursor: int|array{deadline: string, deadlineCounted: int, id: int}|null} $claim
	 * @return array{0: int|array{deadline: string, deadlineCounted: int, id: int}|null, 1: bool} the cursor the
	 *     portion reached and whether its phase is over
	 */
	private function runPortion(array $claim): array
	{
		return $claim['phase'] === self::PHASE_POPULATE
			? $this->populatePortion($claim)
			: $this->cleanupPortion($claim)
		;
	}

	/**
	 * Takes away a portion of the rows of the pair.
	 *
	 * The rows the schedule of a single task writes while the phase is running stand above the cursor, so they
	 * are taken away as well and the filling phase materializes them again from the current registry.
	 *
	 * @param array{templateId: int, triggerName: string, cursor: int} $claim
	 * @return array{0: int, 1: bool}
	 */
	private function cleanupPortion(array $claim): array
	{
		$batchSize = self::getBatchSize();

		$rows = $this
			->buildCleanupQuery($claim['templateId'], $claim['triggerName'], $claim['cursor'], $batchSize)
			->fetchAll()
		;

		$ids = array_column($rows, 'ID');

		if ($ids === [])
		{
			return [$claim['cursor'], true];
		}

		ExpiredSoonTriggerScheduleTable::deleteByFilter(['@ID' => $ids]);

		return [(int)end($ids), count($ids) < $batchSize];
	}

	/**
	 * Builds the rows of a portion of tasks out of the settings the registry holds for the pair right now.
	 *
	 * @param array{templateId: int, triggerName: string,
	 *     cursor: array{deadline: string, deadlineCounted: int, id: int}|null} $claim
	 * @return array{0: array{deadline: string, deadlineCounted: int, id: int}|null, 1: bool}
	 */
	private function populatePortion(array $claim): array
	{
		$applyRules = $this->readApplyRules($claim['templateId'], $claim['triggerName']);
		if ($applyRules === null)
		{
			return [$claim['cursor'], true];
		}

		$now = new DateTime();
		$batchSize = self::getBatchSize();
		$tasks = $this->buildTasksQuery($now, $claim['cursor'], $batchSize)->fetchAll();

		if ($tasks === [])
		{
			return [$claim['cursor'], true];
		}

		$cursor = $claim['cursor'];
		$rows = [];

		foreach ($tasks as $task)
		{
			$deadline = $task['DEADLINE'] ?? null;
			if (!$deadline instanceof DateTime)
			{
				// the selection asks for a deadline ahead of now, so a task without one cannot stand here
				continue;
			}

			$cursor = self::buildTaskCursor($task, $deadline);

			$fireAt = ExpiredSoonTriggerScheduleService::resolveFireAt($deadline, $applyRules, $now);
			if ($fireAt === null)
			{
				continue;
			}

			$rows[] = [
				'TASK_ID' => $cursor['id'],
				'TEMPLATE_ID' => $claim['templateId'],
				'TRIGGER_NAME' => $claim['triggerName'],
				'FIRE_AT' => $fireAt,
			];
		}

		if ($rows !== [])
		{
			ExpiredSoonTriggerScheduleTable::addInsertIgnoreMulti($rows, true);
		}

		return [$cursor, count($tasks) < $batchSize];
	}

	/**
	 * Writes down where the portion got to, and answers whether the queue is worth another run.
	 *
	 * A revision that is no longer the claimed one means the pair has been queued again while the portion was
	 * running: the progress of the portion is dropped, and the pair starts its cleanup from the beginning.
	 *
	 * @param array{key: string, templateId: int, triggerName: string, revision: int, phase: string,
	 *     cursor: int|array{deadline: string, deadlineCounted: int, id: int}|null} $claim
	 * @param int|array{deadline: string, deadlineCounted: int, id: int}|null $cursor
	 */
	private function completePortion(array $claim, int|array|null $cursor, bool $isPhaseOver): bool
	{
		if (!self::lockQueue())
		{
			// the portion is repeated as a whole on the next run: the cleanup finds the rows it already took
			// away gone, and the filling writes the rows it already wrote once more without a second copy
			return self::CONTINUE_EXECUTION;
		}

		try
		{
			$queue = self::loadQueue();
			$applied = self::applyPortion($queue, $claim, $cursor, $isPhaseOver);

			if ($applied !== $queue)
			{
				self::saveQueue($applied);
			}

			return $applied === [] ? self::FINISH_EXECUTION : self::CONTINUE_EXECUTION;
		}
		finally
		{
			self::unlockQueue();
		}
	}

	/**
	 * The queue after a finished portion: the pair moves on only while it stands at the revision the portion
	 * was claimed under. A pair that has been filled to the end leaves the queue - it is not a history of
	 * anything and nothing reads it afterwards.
	 *
	 * @param array<string, array> $queue
	 * @param array{key: string, revision: int, phase: string} $claim
	 * @param int|array{deadline: string, deadlineCounted: int, id: int}|null $cursor
	 * @return array<string, array>
	 */
	private static function applyPortion(array $queue, array $claim, int|array|null $cursor, bool $isPhaseOver): array
	{
		$key = $claim['key'];
		$entry = $queue[$key] ?? null;

		if ($entry === null || (int)($entry['revision'] ?? 0) !== $claim['revision'])
		{
			return $queue;
		}

		if (!$isPhaseOver)
		{
			$queue[$key]['cursor'] = $cursor;

			return $queue;
		}

		if ($claim['phase'] === self::PHASE_CLEANUP)
		{
			$queue[$key]['phase'] = self::PHASE_POPULATE;
			$queue[$key]['cursor'] = null;

			return $queue;
		}

		unset($queue[$key]);

		return $queue;
	}

	/**
	 * The queue with the pairs of one template put into it. A pair already waiting keeps its place in the
	 * queue and gets the next revision, so several saves in a row are one rebuild and not a growing line.
	 *
	 * @param array<string, array> $queue
	 * @param list<string> $triggerNames
	 * @return array<string, array>
	 */
	private static function withEnqueuedPairs(array $queue, int $templateId, array $triggerNames): array
	{
		foreach ($triggerNames as $triggerName)
		{
			if (!is_string($triggerName) || $triggerName === '')
			{
				continue;
			}

			$key = self::buildQueueKey($templateId, $triggerName);

			$queue[$key] = [
				'templateId' => $templateId,
				'triggerName' => $triggerName,
				'revision' => (int)($queue[$key]['revision'] ?? 0) + 1,
				'phase' => self::PHASE_CLEANUP,
				'cursor' => 0,
			];
		}

		return $queue;
	}

	/** The rows of the pair the portion has not taken away yet, in the order the index of the table keeps. */
	private function buildCleanupQuery(int $templateId, string $triggerName, int $cursor, int $limit): Query
	{
		return ExpiredSoonTriggerScheduleTable::query()
			->setSelect(['ID'])
			->where('TEMPLATE_ID', $templateId)
			->where('TRIGGER_NAME', $triggerName)
			->where('ID', '>', $cursor)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
		;
	}

	/**
	 * The tasks that can still wait for a moment of a node: alive, not in a state that raises nothing, and
	 * with a deadline that is still ahead. How far ahead of that deadline the node fires is decided per task
	 * afterwards, because it belongs to the settings of the node and not to the selection.
	 *
	 * The portion is walked by the whole of b_tasks_deadline_ibuk and not by the id of a task. DEADLINE_COUNTED
	 * decides nothing here and is read for one reason only: the index of the deadline is (DEADLINE,
	 * DEADLINE_COUNTED) and InnoDB appends the primary key to it, so exactly this triple is the order the index
	 * already keeps. Ordering by anything else - the id among them - leaves the database sorting the whole set
	 * of tasks with a deadline ahead on every single portion. Do not drop DEADLINE_COUNTED out of the order or
	 * out of the cursor as a field this feature has no business with: it is what keeps the portion reading
	 * forward.
	 *
	 * @param array{deadline: string, deadlineCounted: int, id: int}|null $cursor the position the previous
	 *     portion stopped at, or null to start from the first task of the portal
	 */
	private function buildTasksQuery(DateTime $now, ?array $cursor, int $limit): Query
	{
		$query = TaskTable::query()
			->setSelect(['ID', 'DEADLINE', 'DEADLINE_COUNTED'])
			->where('DEADLINE', '>', $now)
			->where('ZOMBIE', 'N')
			->whereNotIn('STATUS', self::FINAL_STATUSES)
			->setOrder(['DEADLINE' => 'ASC', 'DEADLINE_COUNTED' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
		;

		if ($cursor === null)
		{
			return $query;
		}

		$deadline = new DateTime($cursor['deadline'], self::CURSOR_DATE_FORMAT);

		return $query->where(
			Query::filter()
				->logic('or')
				->where('DEADLINE', '>', $deadline)
				->where(
					Query::filter()
						->where('DEADLINE', $deadline)
						->where(
							Query::filter()
								->logic('or')
								->where('DEADLINE_COUNTED', '>', $cursor['deadlineCounted'])
								->where(
									Query::filter()
										->where('DEADLINE_COUNTED', $cursor['deadlineCounted'])
										->where('ID', '>', $cursor['id'])
								)
						)
				)
		);
	}

	/**
	 * The position of a task in the order the portion walks.
	 *
	 * The deadline is kept as a string of its own format: the queue is serialized into an option, and an object
	 * of a date would tie the portal to the way that object happens to serialize.
	 *
	 * @return array{deadline: string, deadlineCounted: int, id: int}
	 */
	private static function buildTaskCursor(array $task, DateTime $deadline): array
	{
		return [
			'deadline' => $deadline->format(self::CURSOR_DATE_FORMAT),
			'deadlineCounted' => (int)$task['DEADLINE_COUNTED'],
			'id' => (int)$task['ID'],
		];
	}

	/**
	 * The position a portion of the filling starts from, or null to start from the first task of the portal.
	 *
	 * A portal updated while a pair stood in the queue holds the cursor of the previous release - a plain task
	 * id, which addresses no position of this order. Such a pair is filled from the beginning: the rows are
	 * written with duplicates ignored, so the repeated portions cost time and nothing else.
	 *
	 * @return array{deadline: string, deadlineCounted: int, id: int}|null
	 */
	private static function readTaskCursor(mixed $cursor): ?array
	{
		if (!is_array($cursor) || !is_string($cursor['deadline'] ?? null))
		{
			return null;
		}

		$deadline = DateTime::tryParse($cursor['deadline'], self::CURSOR_DATE_FORMAT);
		if ($deadline === null)
		{
			return null;
		}

		return [
			'deadline' => $deadline->format(self::CURSOR_DATE_FORMAT),
			'deadlineCounted' => (int)($cursor['deadlineCounted'] ?? 0),
			'id' => (int)($cursor['id'] ?? 0),
		];
	}

	/**
	 * The settings the registry of bizproc holds for the pair right now, or null when no node of the
	 * TaskExpiredSoonTrigger type stands under that name in an active template of the task document any more.
	 *
	 * Null is the whole answer for a node that was removed, renamed, retyped, deactivated or deleted together
	 * with its template: the cleanup of the pair was the entire rebuild it needed.
	 */
	private function readApplyRules(int $templateId, string $triggerName): ?array
	{
		if (!Loader::includeModule('bizproc'))
		{
			return null;
		}

		$documentType = Document\Task::resolveDocumentType();

		$row = WorkflowTemplateTriggerTable::query()
			->setSelect(['APPLY_RULES'])
			->where('TEMPLATE_ID', $templateId)
			->where('TRIGGER_NAME', $triggerName)
			->where('TRIGGER_TYPE', TaskExpiredSoonTrigger::TRIGGER_TYPE)
			->where('MODULE_ID', $documentType[0])
			->where('ENTITY', $documentType[1])
			->where('DOCUMENT_TYPE', $documentType[2])
			->where('TEMPLATE.ACTIVE', 'Y')
			->setLimit(1)
			->fetch()
		;

		$applyRules = $row['APPLY_RULES'] ?? null;

		return is_array($applyRules) ? $applyRules : null;
	}

	/**
	 * The queue as the portal holds it at this very moment.
	 *
	 * Read past Option on purpose: it keeps the options of a category in the process, while the queue is
	 * written from the hit that saves a template - a cached read would hide a revision raised while the
	 * portion was running, and the portion would write its progress over a rebuild that has to start again.
	 *
	 * Read off the master server for the same reason: the queue is written there, while a replica answers
	 * with the queue of some moments ago - and the pair a template has just put into it would be written
	 * over.
	 *
	 * @return array<string, array>
	 */
	private static function loadQueue(): array
	{
		// the mode belongs inside the read and not around the lock of the caller: lock() turns it on for
		// itself and gives it back unconditionally, so a wrapper around the pair is gone before the read
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$sql = (new SqlExpression(
				'SELECT VALUE FROM b_option WHERE MODULE_ID = ?s AND NAME = ?s',
				self::QUEUE_CATEGORY,
				self::QUEUE_NAME,
			))->compile();

			$value = Application::getConnection()->queryScalar($sql);
			$queue = is_string($value) ? unserialize($value, ['allowed_classes' => false]) : null;

			return is_array($queue) ? $queue : [];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** @param array<string, array> $queue */
	private static function saveQueue(array $queue): void
	{
		if ($queue === [])
		{
			Option::delete(self::QUEUE_CATEGORY, ['name' => self::QUEUE_NAME]);

			return;
		}

		Option::set(self::QUEUE_CATEGORY, self::QUEUE_NAME, serialize($queue));
	}

	/** The template id carries no separator of its own, so the pair is always read back the way it was put in. */
	private static function buildQueueKey(int $templateId, string $triggerName): string
	{
		return $templateId . ':' . $triggerName;
	}

	/**
	 * A pair that does not reach the queue here never reaches it: the event of the template is over, and the
	 * background job that carries the pair has no next run of its own. The wait is paid by a hit whose response
	 * is already sent, so a busy queue is asked again instead of being given up on at the first refusal.
	 */
	private static function lockQueueForEnqueue(): bool
	{
		for ($attempt = 0; $attempt < self::ENQUEUE_LOCK_ATTEMPTS; $attempt++)
		{
			if (self::lockQueue())
			{
				return true;
			}
		}

		return false;
	}

	private static function lockQueue(): bool
	{
		return Application::getConnection()->lock(self::QUEUE_LOCK, self::QUEUE_LOCK_TIMEOUT);
	}

	private static function unlockQueue(): void
	{
		Application::getConnection()->unlock(self::QUEUE_LOCK);
	}

	private static function getBatchSize(): int
	{
		$batchSize = (int)Option::get('tasks', self::BATCH_SIZE_OPTION, (string)self::DEFAULT_BATCH_SIZE);

		return $batchSize > 0 ? $batchSize : self::DEFAULT_BATCH_SIZE;
	}
}
