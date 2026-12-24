<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Scenario\ProjectPulse;

use Bitrix\Bizproc\Internal\Entity\Trigger\ScheduledData;
use Bitrix\Bizproc\Internal\Model\Trigger\TriggerScheduleTable;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Version\TemplateRevisionService;
use Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduledTriggerAgentSyncService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * Turns on the spread start of the collection trigger in the copies of the project pulse agent made before the
 * reference got it.
 *
 * The graph is written by the template loader, so the trigger row and the schedule are rebuilt by the same chain
 * as on any save, and nothing else of the graph is touched.
 */
final class SpreadStartBackfillService
{
	public const SYSTEM_CODE = 'bitrix_ai_project_pulse';
	public const TRIGGER_NAME = 'A2500_0001_0001_0001';

	private const TRIGGER_TYPE = 'ScheduledTrigger';
	private const TRIGGER_ACTIVITY = 'scheduledtrigger';
	private const PROPERTY_SPREAD_START = 'SpreadStart';
	private const SPREAD_START_ENABLED = 'Y';
	private const RUN_DUE_MARGIN = 600;

	public function __construct(
		private readonly AiAgentRepository $aiAgentRepository = new AiAgentRepository(),
		private readonly TemplateRevisionService $revisionService = new TemplateRevisionService(),
		private readonly PilotVersionRepository $pilotRepository = new PilotVersionRepository(),
		private readonly ?ScheduledTriggerAgentSyncService $agentSyncService = null,
		// unix time by the clock of the runner, which compares the runs with the current time of PHP
		private readonly ?\Closure $clock = null,
		// ids the selection of copies is narrowed to; every copy of the portal when null
		private readonly ?array $copyIds = null,
	)
	{
	}

	/**
	 * A node that does not know the property drops it when the template is saved, so the flag can be written only
	 * once the updated activity is in place.
	 */
	public function isRuntimeReady(): bool
	{
		if (!\CBPRuntime::getRuntime()->includeActivityFile(self::TRIGGER_ACTIVITY))
		{
			return false;
		}

		return defined(\CBPScheduledTrigger::class . '::PROPERTY_SPREAD_START');
	}

	public function countCopies(): int
	{
		return (int)$this->buildCopyQuery()->queryCountTotal();
	}

	/**
	 * @return list<int>
	 */
	public function selectCopyIds(int $afterId, int $limit): array
	{
		$rows = $this->buildCopyQuery()
			->setSelect(['ID'])
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	public function backfill(int $templateId): SpreadStartBackfillOutcome
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$outcome = $this->backfillLocked($templateId);
			// a run that comes while the copy is written leaves the copy as it was, for a later round
			if ($outcome === SpreadStartBackfillOutcome::RunDue)
			{
				$this->rollbackQuietly();
			}
			else
			{
				$connection->commitTransaction();
			}

			return $outcome;
		}
		catch (\Throwable $exception)
		{
			$this->rollbackQuietly();

			// the id has to be in the message: the log is the only trace of a copy the pass gives up on
			Application::getInstance()->getExceptionHandler()->writeToLog(
				new \RuntimeException(
					'Project pulse spread start backfill failed, template id: ' . $templateId,
					0,
					$exception,
				),
			);

			return SpreadStartBackfillOutcome::Failed;
		}
	}

	private function backfillLocked(int $templateId): SpreadStartBackfillOutcome
	{
		// the graph is read under the row lock and straight from the table, not from the cache of the loader:
		// an edit of the copy made in between must not be overwritten by the graph read before it
		if (!WorkflowTemplateTable::lockRow($templateId))
		{
			return SpreadStartBackfillOutcome::NoTrigger;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['TEMPLATE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		$graph = $row['TEMPLATE'] ?? null;
		if (!is_array($graph))
		{
			return SpreadStartBackfillOutcome::NoTrigger;
		}

		$nodeIndex = $this->findTriggerIndex($graph);
		if ($nodeIndex === null)
		{
			return SpreadStartBackfillOutcome::NoTrigger;
		}

		$properties = $graph[0]['Children'][$nodeIndex]['Properties'] ?? [];
		if (($properties[self::PROPERTY_SPREAD_START] ?? null) === self::SPREAD_START_ENABLED)
		{
			return SpreadStartBackfillOutcome::AlreadySet;
		}

		// a write of the graph deletes the drafts and stops the pilot of the template: such a copy is left to
		// the upgrade made by its owner, and the log names it
		if (
			WorkflowTemplateDraftTable::getLatestDraftByTemplateId($templateId) !== null
			|| $this->pilotRepository->hasPilot($templateId)
		)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				new \RuntimeException(
					'Project pulse spread start backfill skipped a copy with a draft or a pilot, template id: '
					. $templateId,
				),
			);

			return SpreadStartBackfillOutcome::HasDraftOrPilot;
		}

		$schedulesBefore = $this->fetchSchedules($templateId);
		if ($this->hasRunDue($schedulesBefore))
		{
			return SpreadStartBackfillOutcome::RunDue;
		}

		$installedVersion = $this->aiAgentRepository->getOriginSystemVersion($templateId);
		$isUncustomized = $installedVersion === $this->revisionService->calculateRevision($graph);

		$graph[0]['Children'][$nodeIndex]['Properties'][self::PROPERTY_SPREAD_START] = self::SPREAD_START_ENABLED;

		\CBPWorkflowTemplateLoader::update(
			$templateId,
			['TEMPLATE' => $graph],
			systemImport: true,
			validationRequired: false,
			rowLocked: true,
			journalChange: false,
		);
		if (!$this->restoreNextRuns($schedulesBefore, $this->fetchSchedules($templateId)))
		{
			return SpreadStartBackfillOutcome::RunDue;
		}

		// a copy nobody changed stays at the installed version, otherwise the grid would show it as modified
		if ($isUncustomized)
		{
			$this->aiAgentRepository->saveOriginSystemVersion(
				$templateId,
				$this->revisionService->calculateRevision($graph),
			);
		}

		return SpreadStartBackfillOutcome::Updated;
	}

	/**
	 * @return array<string, array{ID: int, SCHEDULE_DATA: mixed, NEXT_RUN_AT: ?DateTime}> rows by trigger name
	 */
	private function fetchSchedules(int $templateId): array
	{
		$rows = TriggerScheduleTable::query()
			->setSelect(['ID', 'TRIGGER_NAME', 'SCHEDULE_DATA', 'NEXT_RUN_AT'])
			->where('TEMPLATE_ID', $templateId)
			->fetchAll()
		;

		return array_column($rows, null, 'TRIGGER_NAME');
	}

	/**
	 * The runner sends a due run and moves it to the next period on its own, without the lock of the template, so a
	 * run brought back after the save could be the one already sent. A copy with a run due now or soon is left for
	 * a later round, and the runs restored after the save are only the ones the runner does not touch meanwhile.
	 *
	 * @param array<string, array{ID: int, SCHEDULE_DATA: mixed, NEXT_RUN_AT: ?DateTime}> $schedules
	 */
	private function hasRunDue(array $schedules): bool
	{
		$limit = $this->now() + self::RUN_DUE_MARGIN;
		foreach ($schedules as $schedule)
		{
			$nextRunAt = $schedule['NEXT_RUN_AT'] ?? null;
			if ($nextRunAt instanceof DateTime && $nextRunAt->getTimestamp() <= $limit)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The save of the graph builds every schedule of the copy anew: it dates the start by the current day and counts
	 * the next run from the current time. The write must not move a run of the copy, and a schedule with an interval
	 * counts its calendar from the date of the start, so a schedule whose conditions are the ones it had before the
	 * write gets its data and its next run back, and only the flag of the spread start is taken from the build.
	 *
	 * The save counts a run before it writes the row, and the runner sends a due run and moves it on its own, without
	 * the lock of the template: a run the runner has sent meanwhile could be written back by the save as well as
	 * restored here. The runner sends only runs not later than its current time, so every run of the copy, restored
	 * or not, has to be still ahead by the clock the runner takes due runs by. The save holds the rows of the copy,
	 * so from now on the runner cannot move a run before the write is over.
	 *
	 * @param array<string, array{ID: int, SCHEDULE_DATA: mixed, NEXT_RUN_AT: ?DateTime}> $before
	 * @param array<string, array{ID: int, SCHEDULE_DATA: mixed, NEXT_RUN_AT: ?DateTime}> $after
	 *
	 * @return bool false when a run of the copy has come, and the write has to be taken back
	 */
	private function restoreNextRuns(array $before, array $after): bool
	{
		$now = $this->now();
		$restored = [];
		foreach ($after as $triggerName => $row)
		{
			$nextRunAt = $row['NEXT_RUN_AT'];
			$previous = $before[$triggerName] ?? null;
			if (
				$previous !== null
				&& is_array($previous['SCHEDULE_DATA'])
				&& is_array($row['SCHEDULE_DATA'])
				&& $this->describeConditions($previous['SCHEDULE_DATA'])
					=== $this->describeConditions($row['SCHEDULE_DATA'])
			)
			{
				$scheduleData = $previous['SCHEDULE_DATA'];
				$scheduleData['SPREAD_START'] = $row['SCHEDULE_DATA']['SPREAD_START'] ?? false;
				if (
					$scheduleData !== $row['SCHEDULE_DATA']
					|| $previous['NEXT_RUN_AT']?->getTimestamp() !== $nextRunAt?->getTimestamp()
				)
				{
					$nextRunAt = $previous['NEXT_RUN_AT'];
					$restored[$row['ID']] = ['SCHEDULE_DATA' => $scheduleData, 'NEXT_RUN_AT' => $nextRunAt];
				}
			}

			if ($nextRunAt instanceof DateTime && $nextRunAt->getTimestamp() <= $now)
			{
				return false;
			}
		}

		foreach ($restored as $scheduleId => $fields)
		{
			$result = TriggerScheduleTable::update($scheduleId, $fields);
			if (!$result->isSuccess())
			{
				throw new SystemException(implode('; ', $result->getErrorMessages()));
			}
		}

		if ($restored !== [])
		{
			$this->getAgentSyncService()->syncAgentSchedule();
		}

		return true;
	}

	/**
	 * Conditions of a run: the data of the schedule without the flag the backfill writes, and with the time of
	 * the start only, since every build of a schedule dates its start by the day of the build.
	 */
	private function describeConditions(mixed $scheduleData): array
	{
		$conditions = ScheduledData::fromArray(is_array($scheduleData) ? $scheduleData : [])->toArray();
		unset($conditions['SPREAD_START']);
		$conditions['START_AT'] = substr((string)$conditions['START_AT'], 11);

		return $conditions;
	}

	private function rollbackQuietly(): void
	{
		// a rollback nested in a transaction of the caller takes the rows back to the savepoint and throws afterwards
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (\Throwable)
		{
		}
	}

	private function now(): int
	{
		return $this->clock === null ? time() : ($this->clock)();
	}

	private function getAgentSyncService(): ScheduledTriggerAgentSyncService
	{
		return $this->agentSyncService
			?? ServiceLocator::getInstance()->get(ScheduledTriggerAgentSyncService::class)
		;
	}

	private function findTriggerIndex(array $graph): int|string|null
	{
		$children = $graph[0]['Children'] ?? null;
		if (!is_array($children))
		{
			return null;
		}

		foreach ($children as $index => $child)
		{
			if (
				is_array($child)
				&& ($child['Type'] ?? null) === self::TRIGGER_TYPE
				&& ($child['Name'] ?? null) === self::TRIGGER_NAME
			)
			{
				return $index;
			}
		}

		return null;
	}

	private function buildCopyQuery(): Query
	{
		$query = WorkflowTemplateTable::query()
			->registerRuntimeField(
				'ORIGIN_SETTING',
				new Reference(
					'ORIGIN_SETTING',
					WorkflowTemplateSettingsTable::class,
					Join::on('this.ID', 'ref.TEMPLATE_ID')
						->where('ref.NAME', WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->where('ORIGIN_SETTING.VALUE', self::SYSTEM_CODE)
			->whereNull('SYSTEM_CODE')
		;
		if ($this->copyIds !== null)
		{
			// no template has id 0, and an empty list would make the condition invalid
			$query->whereIn('ID', $this->copyIds ?: [0]);
		}

		return $query;
	}
}
