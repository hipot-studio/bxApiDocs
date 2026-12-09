<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Internal\Model\AutomationStat\AutomationDailyStatTable;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\ForgottenWorkflowCounterService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The metrics of the health of the automation, read per template for the templates of one page: how many
 * processes of each are running right now, how many were started over the window of the observation and
 * how many of the running ones are forgotten, together with the state of the template they make up
 * {@see TemplateHealthState}.
 *
 * The area is taken already built {@see HealthScope}, so the roles of the user are walked once per request
 * and the readings cannot disagree about what they answer for. The number of reads does not depend on
 * the number of templates: the intersection with the area and one grouped reading per metric.
 */
final class AutomationHealthReader
{
	/** The largest page of the catalogue of templates. */
	public const MAX_TEMPLATE_IDS = 100;

	private const RUNNING_ALIAS = 'RUNNING_CNT';
	private const STARTED_ALIAS = 'STARTED_SUM';
	private const LOGGER_ID = 'bizproc.automation_stat';

	private readonly ForgottenWorkflowCounterService $forgottenCounter;

	/**
	 * @param class-string<DataManager> $instanceTable the instances of processes; replaced by tests only
	 * @param class-string<DataManager> $bucketTable the daily buckets of starts; replaced by tests only
	 * @param LoggerInterface|null $logger where the failed readings go; null takes the logger of the module
	 * @param ForgottenWorkflowCounterService|null $forgottenCounter the count of the forgotten processes; null
	 * takes the service of the module
	 */
	public function __construct(
		private readonly HealthScope $scope,
		private readonly string $instanceTable = WorkflowInstanceTable::class,
		private readonly string $bucketTable = AutomationDailyStatTable::class,
		private ?LoggerInterface $logger = null,
		?ForgottenWorkflowCounterService $forgottenCounter = null,
	)
	{
		$this->forgottenCounter = $forgottenCounter ?? new ForgottenWorkflowCounterService();
	}

	/**
	 * @param list<int> $templateIds The templates of the page; more than {@see MAX_TEMPLATE_IDS} is refused.
	 * @param DateTime|null $now The control moment the window is measured against; null takes the current one.
	 *
	 * @return array<int, array{running: int|null, started: int|null, forgotten: int|null,
	 * state: TemplateHealthState}> Keyed by the templates of the list the area lets in, in the ascending order
	 * of their identifiers. A template without a row of a grouped reading gets zero. `running` and `forgotten`
	 * are null when their reading failed; `started` is null when its reading failed or when the window is not
	 * covered by the observation: a sum over days the portal was not yet counting is a number lower than the
	 * truth and indistinguishable from one. `state` follows {@see TemplateHealthState::fromMetrics()}.
	 *
	 * @throws ArgumentOutOfRangeException
	 */
	public function readByTemplates(array $templateIds, ?DateTime $now = null): array
	{
		if (count($templateIds) > self::MAX_TEMPLATE_IDS)
		{
			throw new ArgumentOutOfRangeException('templateIds', 0, self::MAX_TEMPLATE_IDS);
		}

		if (!$templateIds)
		{
			return [];
		}

		// A failure of the intersection is not caught: without it there is no answer to give at all.
		$ids = $this->scope->filterTemplateIds($templateIds);
		if (!$ids)
		{
			return [];
		}

		$now ??= new DateTime();
		$running = $this->countRunning($ids);
		$started = $this->sumStarted($ids, $now);
		$forgotten = $this->countForgotten($ids);

		$answer = [];
		foreach ($ids as $id)
		{
			$templateStarted = $started === null ? null : ($started[$id] ?? 0);
			$templateForgotten = $forgotten === null ? null : ($forgotten[$id] ?? 0);

			$answer[$id] = [
				'running' => $running === null ? null : ($running[$id] ?? 0),
				'started' => $templateStarted,
				'forgotten' => $templateForgotten,
				'state' => TemplateHealthState::fromMetrics($templateForgotten, $templateStarted),
			];
		}

		return $answer;
	}

	/**
	 * Processes of each template that are started and not finished yet, or null when the reading failed.
	 *
	 * A state row is no proof of a living process: an ordinary completion leaves it behind, and only an
	 * explicit kill removes it, so what tells a running process is the row of its instance - the very way
	 * {@see \Bitrix\Bizproc\Internal\Repository\WorkflowStateRepository\WorkflowStateRepository} tells a
	 * finished one. The count is therefore led by the instances, which hold the living processes alone,
	 * and not by the states, which hold the history of a year.
	 *
	 * The state is joined for one question the instance cannot answer: a process whose document was
	 * deleted is marked by {@see WorkflowStateTable::maskAsZombie()} on the state row and nowhere else.
	 *
	 * @param list<int> $ids
	 *
	 * @return array<int, int>|null
	 */
	private function countRunning(array $ids): ?array
	{
		try
		{
			$rows = $this->instanceTable::query()
				->addSelect('WORKFLOW_TEMPLATE_ID')
				->addSelect(Query::expr(self::RUNNING_ALIAS)->count('ID'))
				->whereIn('WORKFLOW_TEMPLATE_ID', $ids)
				// A debug run is not counted as a start either.
				->where('STARTED_EVENT_TYPE', '!=', \CBPDocumentEventType::Debug)
				// States marked for deletion are told apart by ENTITY alone: MODULE_ID is nullable, so
				// `MODULE_ID != 'bizproc'` would silently drop every row where it is NULL.
				->where('STATE.ENTITY', '!=', WorkflowStateTable::ZOMBIE_DOCUMENT_ID[1])
				->setGroup(['WORKFLOW_TEMPLATE_ID'])
				->fetchAll()
			;
		}
		catch (SqlQueryException $exception)
		{
			$this->getLogger()->error(
				'The reading of the running processes failed: ' . $exception->getMessage(),
				['exception' => $exception],
			);

			return null;
		}

		return $this->valuesByTemplate($rows, 'WORKFLOW_TEMPLATE_ID', self::RUNNING_ALIAS);
	}

	/**
	 * Starts of each template collected over the window, or null while the observation does not cover the
	 * whole of it or when the reading failed. The coverage is asked before the buckets are read: a count
	 * that is known to be short must not reach the page at all. It is a property of the portal and not of a
	 * template, so it decides for the whole page.
	 *
	 * @param list<int> $ids
	 *
	 * @return array<int, int>|null
	 */
	private function sumStarted(array $ids, DateTime $now): ?array
	{
		if (!ObservationStart::isWindowCovered($now))
		{
			return null;
		}

		$window = ObservationStart::window($now);

		try
		{
			$rows = $this->bucketTable::query()
				->addSelect('TEMPLATE_ID')
				->addSelect(Query::expr(self::STARTED_ALIAS)->sum('STARTED_CNT'))
				->whereIn('TEMPLATE_ID', $ids)
				->where('STAT_DATE', '>=', $window['from'])
				->where('STAT_DATE', '<=', $window['to'])
				->setGroup(['TEMPLATE_ID'])
				->fetchAll()
			;
		}
		catch (SqlQueryException $exception)
		{
			$this->getLogger()->error(
				'The reading of the started processes failed: ' . $exception->getMessage(),
				['exception' => $exception],
			);

			return null;
		}

		return $this->valuesByTemplate($rows, 'TEMPLATE_ID', self::STARTED_ALIAS);
	}

	/**
	 * Forgotten processes of each template, or null when the reading failed. What a forgotten process is
	 * belongs to the service of the module; this reading only puts it beside the other metrics.
	 *
	 * @param list<int> $ids
	 *
	 * @return array<int, int>|null
	 */
	private function countForgotten(array $ids): ?array
	{
		try
		{
			return $this->forgottenCounter->getCountsByTemplateIds($ids);
		}
		catch (SqlQueryException $exception)
		{
			$this->getLogger()->error(
				'The reading of the forgotten processes failed: ' . $exception->getMessage(),
				['exception' => $exception],
			);

			return null;
		}
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 *
	 * @return array<int, int>
	 */
	private function valuesByTemplate(array $rows, string $templateKey, string $valueKey): array
	{
		$values = [];
		foreach ($rows as $row)
		{
			$values[(int)$row[$templateKey]] = (int)$row[$valueKey];
		}

		return $values;
	}
}
