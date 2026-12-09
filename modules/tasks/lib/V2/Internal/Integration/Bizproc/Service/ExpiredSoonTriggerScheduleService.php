<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Integration\Bizproc\Document\Task as TaskDocument;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\TaskExpiredSoonTrigger;
use Bitrix\Tasks\V2\Internal\Model\ExpiredSoonTriggerScheduleTable;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\TaskStatusMapper;
use Closure;

/**
 * Brings the schedule of one task in line with its current deadline and the settings the trigger registry
 * holds right now.
 *
 * The registry of bizproc and the task itself stay the only sources: nothing is read from the rows this
 * service writes, so a row that is gone costs a recalculation and never a wrong moment. The nodes of the
 * registry change in the request that saves a template, and that request drops the cache of them itself, so
 * the schedule of a task costs no read of the registry and no bizproc at all. The task is read only where
 * there is a node to schedule it by: a portal that configured none pays nothing for the feature.
 */
final class ExpiredSoonTriggerScheduleService
{
	private const SECONDS_IN_HOUR = 3600;
	private const SECONDS_IN_DAY = 86400;

	/**
	 * The settings of the nodes are dropped by the save of a template, so the hour is not how long a change
	 * waits - it is how long a change that lost its invalidation waits.
	 */
	private const REGISTRY_CACHE_TTL = 3600;
	private const REGISTRY_CACHE_TABLE = 'tasks_expired_soon_trigger';
	private const REGISTRY_CACHE_KEY = 'tasks.expired_soon_trigger.nodes.v1';

	/**
	 * A task in one of these states raises nothing, therefore it waits for nothing either (AC-010). A declined
	 * task is not one of them: it is still expected to be worked on, which is how Counter\Agent reads it too.
	 */
	private const FINAL_STATUSES = [
		Status::SUPPOSEDLY_COMPLETED,
		Status::COMPLETED,
		Status::DEFERRED,
	];

	/** @var Closure(): list<array{templateId: int, triggerName: string, offset: int}> */
	private readonly Closure $nodeLoader;

	/**
	 * @param Closure|null $nodeLoader reads the nodes past the cache: the registry of bizproc when omitted
	 * @param string $registryCacheKey the slot of the managed cache the nodes read by $nodeLoader are kept in
	 */
	public function __construct(
		?Closure $nodeLoader = null,
		private readonly string $registryCacheKey = self::REGISTRY_CACHE_KEY,
	)
	{
		$this->nodeLoader = $nodeLoader ?? self::loadScheduledNodes(...);
	}

	/**
	 * Whether a task in this state waits for no moment at all. An unknown state is read as a working one.
	 */
	public static function isFinalStatus(?Task\Status $status): bool
	{
		if ($status === null)
		{
			return false;
		}

		return in_array((new TaskStatusMapper())->mapFromEnum($status), self::FINAL_STATUSES, true);
	}

	/**
	 * Rewrites every row of the task: the ones its current deadline and the current registry describe, and
	 * only those that are still ahead. A task without a deadline, in a final state, or already gone keeps no
	 * rows at all.
	 */
	public function syncByTask(int $taskId): void
	{
		$this->sync($taskId, true);
	}

	/**
	 * Writes the rows of a task that has just been created. A task is born without rows of its own, so the
	 * cleanup of a sync would take away nothing here, on every single creation of a task on the portal.
	 */
	public function fillByNewTask(int $taskId): void
	{
		$this->sync($taskId, false);
	}

	/**
	 * Drops every moment the task is waiting for. Unlike a sync it reads neither the task nor the registry,
	 * so it also answers for a task that is already deleted.
	 */
	public function deleteByTask(int $taskId): void
	{
		if ($taskId <= 0)
		{
			return;
		}

		ExpiredSoonTriggerScheduleTable::deleteByFilter(['=TASK_ID' => $taskId]);
	}

	/**
	 * Takes the settings of the nodes away, so that the next task reads them from the registry again.
	 *
	 * Belongs to the request that changed the registry and has to happen in it: a request that arrives
	 * between that one and its background work would otherwise schedule by the settings of yesterday.
	 */
	public static function invalidateRegistryCache(string $registryCacheKey = self::REGISTRY_CACHE_KEY): void
	{
		Application::getInstance()->getManagedCache()->clean(
			self::buildRegistryCacheKey($registryCacheKey),
			self::REGISTRY_CACHE_TABLE,
		);
	}

	/**
	 * The moment one node has to fire for this deadline, or null when it describes none that is still ahead.
	 *
	 * A period that already passed is not materialized (AC-006), and a period the designer could not have
	 * produced - an empty or non-numeric number, an unknown unit, a number outside the range of that unit -
	 * is dropped rather than guessed: the row of the registry can be written past the designer.
	 *
	 * @param array $applyRules APPLY_RULES of the registry row
	 */
	public static function resolveFireAt(DateTime $deadline, array $applyRules, DateTime $now): ?DateTime
	{
		$offset = self::resolveOffset($applyRules);

		return $offset === null ? null : self::resolveFutureMoment($deadline, $offset, $now);
	}

	/**
	 * @param bool $keepsRows whether the task can already have rows the new ones have to replace
	 */
	private function sync(int $taskId, bool $keepsRows): void
	{
		if ($taskId <= 0)
		{
			return;
		}

		// The nodes come first: with none of them the task is scheduled by nothing, and reading it would be
		// a query every portal without the feature pays on every task it saves.
		$nodes = $this->getScheduledNodes();
		$deadline = $nodes === [] ? null : $this->resolveScheduledDeadline($taskId);

		if ($deadline === null)
		{
			// Rows outlive the nodes that described them: the registry can be emptied long before the
			// rebuild of the portal walks up to this task.
			if ($keepsRows)
			{
				$this->deleteByTask($taskId);
			}

			return;
		}

		// Built before anything is removed: the moments follow from the settings alone, so the task is left
		// without its rows for the width of two statements.
		$rows = $this->buildRows($nodes, $taskId, $deadline);

		if ($keepsRows)
		{
			$this->deleteByTask($taskId);
		}

		if ($rows !== [])
		{
			ExpiredSoonTriggerScheduleTable::addInsertIgnoreMulti($rows, true);
		}
	}

	/**
	 * How long before the deadline the node fires, in seconds, or null when its settings describe no period.
	 */
	private static function resolveOffset(array $applyRules): ?int
	{
		$properties = $applyRules['Properties'] ?? null;
		if (!is_array($properties))
		{
			return null;
		}

		// The designer sends the number as a string, and the properties next to it belong to other concerns.
		$rawPeriod = $properties[TaskExpiredSoonTrigger::PROPERTY_PERIOD] ?? null;
		$period = is_scalar($rawPeriod) ? (int)$rawPeriod : 0;

		$unit = $properties[TaskExpiredSoonTrigger::PROPERTY_PERIOD_UNIT] ?? null;
		// The upper bound is what keeps the multiplication below inside an int.
		$maxPeriod = is_string($unit) ? TaskExpiredSoonTrigger::MAX_PERIOD[$unit] ?? null : null;

		if ($maxPeriod === null || $period < TaskExpiredSoonTrigger::MIN_PERIOD || $period > $maxPeriod)
		{
			return null;
		}

		$secondsInUnit = match ($unit)
		{
			TaskExpiredSoonTrigger::UNIT_HOUR => self::SECONDS_IN_HOUR,
			TaskExpiredSoonTrigger::UNIT_DAY => self::SECONDS_IN_DAY,
			default => null,
		};

		return $secondsInUnit === null ? null : $period * $secondsInUnit;
	}

	/** The moment that many seconds before the deadline, or null when it is not ahead of now (AC-006). */
	private static function resolveFutureMoment(DateTime $deadline, int $offset, DateTime $now): ?DateTime
	{
		$fireAt = DateTime::createFromTimestamp($deadline->getTimestamp() - $offset);

		return $fireAt->getTimestamp() > $now->getTimestamp() ? $fireAt : null;
	}

	/**
	 * The deadline the task is scheduled by, or null while the task raises nothing: it is gone, it is in the
	 * recycle bin, it reached a final state, or it has no deadline at all.
	 */
	private function resolveScheduledDeadline(int $taskId): ?DateTime
	{
		$task = TaskTable::query()
			->setSelect(['DEADLINE', 'STATUS', 'ZOMBIE'])
			->where('ID', $taskId)
			->setLimit(1)
			->fetch()
		;

		if (!is_array($task) || ($task['ZOMBIE'] ?? 'N') === 'Y')
		{
			return null;
		}

		if (in_array((int)($task['STATUS'] ?? 0), self::FINAL_STATUSES, true))
		{
			return null;
		}

		$deadline = $task['DEADLINE'] ?? null;

		return $deadline instanceof DateTime ? $deadline : null;
	}

	/**
	 * @param list<array{templateId: int, triggerName: string, offset: int}> $nodes
	 * @return list<array{TASK_ID: int, TEMPLATE_ID: int, TRIGGER_NAME: string, FIRE_AT: DateTime}>
	 */
	private function buildRows(array $nodes, int $taskId, DateTime $deadline): array
	{
		$now = new DateTime();
		$rows = [];

		foreach ($nodes as $node)
		{
			$fireAt = self::resolveFutureMoment($deadline, $node['offset'], $now);
			if ($fireAt === null)
			{
				continue;
			}

			$rows[] = [
				'TASK_ID' => $taskId,
				'TEMPLATE_ID' => $node['templateId'],
				'TRIGGER_NAME' => $node['triggerName'],
				'FIRE_AT' => $fireAt,
			];
		}

		return $rows;
	}

	/**
	 * The nodes of the portal, as the registry described them the last time it was read.
	 *
	 * A portal that has none of them caches exactly that: the empty list is the answer of the cache and not
	 * a miss of it, so the portal that never configured the feature is the one that pays the least for it.
	 *
	 * @return list<array{templateId: int, triggerName: string, offset: int}>
	 */
	private function getScheduledNodes(): array
	{
		$managedCache = Application::getInstance()->getManagedCache();
		$key = self::buildRegistryCacheKey($this->registryCacheKey);

		if ($managedCache->read(self::REGISTRY_CACHE_TTL, $key, self::REGISTRY_CACHE_TABLE))
		{
			$cached = $managedCache->get($key);
			// false is the only thing a cache holding nothing answers, and a list is the only thing this
			// key is ever written with.
			if ($cached !== false)
			{
				return $cached;
			}
		}

		$nodes = ($this->nodeLoader)();
		$managedCache->set($key, $nodes);

		return $nodes;
	}

	/**
	 * Nodes of active templates that stand on the task document, straight from the registry of bizproc: the
	 * module keeps no copy of them, so an inactive or deleted template stops describing anything at once.
	 *
	 * The settings are counted into seconds right here, once per read of the registry and not once per task.
	 * A node whose settings describe no period does not reach the list at all.
	 *
	 * @return list<array{templateId: int, triggerName: string, offset: int}>
	 */
	public static function loadScheduledNodes(): array
	{
		if (!Loader::includeModule('bizproc') || !class_exists(WorkflowTemplateTriggerTable::class))
		{
			return [];
		}

		$documentType = TaskDocument::resolveDocumentType();

		$registryRows = WorkflowTemplateTriggerTable::query()
			->setSelect(['TEMPLATE_ID', 'TRIGGER_NAME', 'APPLY_RULES'])
			->where('TRIGGER_TYPE', TaskExpiredSoonTrigger::TRIGGER_TYPE)
			->where('MODULE_ID', $documentType[0])
			->where('ENTITY', $documentType[1])
			->where('DOCUMENT_TYPE', $documentType[2])
			->where('TEMPLATE.ACTIVE', 'Y')
			->fetchAll()
		;

		$nodes = [];

		foreach ($registryRows as $registryRow)
		{
			$triggerName = (string)($registryRow['TRIGGER_NAME'] ?? '');
			$applyRules = $registryRow['APPLY_RULES'] ?? null;
			$offset = is_array($applyRules) ? self::resolveOffset($applyRules) : null;

			if ($triggerName === '' || $offset === null)
			{
				continue;
			}

			$nodes[] = [
				'templateId' => (int)($registryRow['TEMPLATE_ID'] ?? 0),
				'triggerName' => $triggerName,
				'offset' => $offset,
			];
		}

		return $nodes;
	}

	/** One key per document type: the registry describes the nodes of one of them and never of both. */
	private static function buildRegistryCacheKey(string $registryCacheKey = self::REGISTRY_CACHE_KEY): string
	{
		return $registryCacheKey . '.' . implode('.', TaskDocument::resolveDocumentType());
	}
}
