<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue;
use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\WorkflowState\IterationBudgetHolder;
use Bitrix\Bizproc\Public\Activity\Structure\FlowDirectedActivity;
use Bitrix\Main\Localization\Loc;

/**
 * The loop of a rule group of a complex node: repeats its body - the constructions below it in the group -
 * until the exit condition is met, the limit of iterations is reached, the end date comes or the process runs
 * out of its budget of iterations. Every way out leaves through the one output of the loop.
 *
 * A loop left with none of its own bounds at the start - no limit, no end date and no exit condition - is skipped
 * instead of running on the budget alone: it runs no iteration and the process goes on past it.
 *
 * The exit condition is a child `IfElseActivity` built like the "Condition" block: its first group is the
 * condition, so leaving through port 0 means "met". The loop pauses between iterations by a subscription of
 * its own and is resumed by the event of that subscription.
 *
 * Not a {@see \Bitrix\Bizproc\Internal\Entity\Activity\Interface\FlowCompositeActivity}: the root of a node
 * process refuses it with children, so it lives inside a complex node only.
 *
 * @property-read string|array $InputNames
 * @property-read string $CheckName
 * @property-read mixed $Limit
 * @property-read mixed $IntervalValue
 * @property-read string $IntervalUnit
 * @property-read mixed $EndAt
 */
final class CBPNodeLoopActivity extends FlowDirectedActivity implements
	IBPActivityExternalEventListener,
	IBPActivityDebugEventListener
{
	private const PARAM_INPUT_NAMES = 'InputNames';
	private const PARAM_CHECK_NAME = 'CheckName';
	private const PARAM_LIMIT = 'Limit';
	private const PARAM_INTERVAL_VALUE = 'IntervalValue';
	private const PARAM_INTERVAL_UNIT = 'IntervalUnit';
	private const PARAM_END_AT = 'EndAt';

	public const RETURN_ITERATION = 'Iteration';
	public const RETURN_STARTED_AT = 'StartedAt';
	public const RETURN_LAST_ITERATION_AT = 'LastIterationAt';

	private const UNIT_SECONDS = ['m' => 60, 'h' => 3600, 'd' => 86400];
	private const DEFAULT_UNIT = 'm';
	/** A hundred years: any longer duration is held to it, so that a moment in time stays an integer. */
	private const MAX_DURATION_SECONDS = 3_153_600_000;
	private const CHECK_EXIT_PORT = 0;

	private int $iterationsStarted = 0;
	private int $startedAt = 0;
	private ?int $lastIterationStartedAt = null;
	private ?int $deadline = null;
	private bool $exitRequested = false;
	private bool $awaitingResume = false;
	private int $subscriptionId = 0;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = array_merge(
			$this->arProperties,
			[
				self::PARAM_INPUT_NAMES => [],
				self::PARAM_CHECK_NAME => '',
				self::PARAM_LIMIT => '',
				self::PARAM_INTERVAL_VALUE => '',
				self::PARAM_INTERVAL_UNIT => self::DEFAULT_UNIT,
				self::PARAM_END_AT => '',
				self::RETURN_ITERATION => null,
				self::RETURN_STARTED_AT => null,
				self::RETURN_LAST_ITERATION_AT => null,
			],
		);

		$this->setPropertiesTypes([
			self::RETURN_ITERATION => ['Type' => FieldType::INT],
			self::RETURN_STARTED_AT => ['Type' => FieldType::DATETIME],
			self::RETURN_LAST_ITERATION_AT => ['Type' => FieldType::DATETIME],
		]);
	}

	protected function reInitialize()
	{
		parent::reInitialize();

		$this->resetLoopState();
	}

	public function execute(): int
	{
		$this->startLoop();

		if (!$this->hasOwnBound())
		{
			$this->trackError((string)Loc::getMessage('BPNLA_SKIPPED_NO_BOUNDS'));

			return $this->finish();
		}

		return $this->runStep() ? CBPActivityExecutionStatus::Executing : $this->finish();
	}

	public function cancel()
	{
		$this->unsubscribe();

		return CBPActivityExecutionStatus::Closed;
	}

	public function onExternalEvent($arEventParameters = [])
	{
		if (!$this->isAwaitingResume())
		{
			return;
		}

		$this->unsubscribe();

		if (!$this->runStep())
		{
			$this->closeLoop();
		}
	}

	public function onDebugEvent(array $eventParameters = [])
	{
		$this->onExternalEvent($eventParameters);
	}

	/** Whether the loop waits between two iterations, and not runs its body or its check. */
	public function isAwaitingResume(): bool
	{
		return $this->awaitingResume && $this->executionStatus === CBPActivityExecutionStatus::Executing;
	}

	/** A check that has not succeeded ends the loop: it would fail the same way at every next step. */
	public function onEvent(CBPActivity $sender, $arEventParameters = []): void
	{
		if ($sender->getName() === $this->getCheckName())
		{
			if (
				$sender->executionResult !== CBPActivityExecutionResult::Succeeded
				|| $sender->getOutputPortId() === self::CHECK_EXIT_PORT
			)
			{
				$this->exitRequested = true;
			}
			else
			{
				$this->beginIteration();
			}
		}

		parent::onEvent($sender, $arEventParameters);
	}

	/** @return list<string> */
	protected function getStartActivityNames(): array
	{
		if ($this->hasCheck())
		{
			return [$this->getCheckName() . self::LINK_DELIMITER . 'i0'];
		}

		return $this->getBodyStartNames();
	}

	/**
	 * Reached from the check when nothing is linked to its negative branch, and from a dead end of the body: the
	 * latter ends one iteration and not the loop.
	 */
	protected function onDeadEndReached(CBPActivity $lastActivity): array
	{
		if ($lastActivity->getName() === $this->getCheckName() && !$this->exitRequested)
		{
			return $this->getBodyStartNames();
		}

		return [];
	}

	/** The queue has drained: after the check that let the loop go, or after an iteration of the body. */
	protected function close(): void
	{
		if ($this->executionStatus !== CBPActivityExecutionStatus::Executing || $this->exitRequested)
		{
			$this->closeLoop();

			return;
		}

		if (!$this->completeIteration())
		{
			$this->closeLoop();
		}
	}

	private function startLoop(): void
	{
		$this->resetLoopState();

		$this->startedAt = time();
		$this->deadline = $this->resolveEndAt();

		$this->setProperties([self::RETURN_STARTED_AT => new Value\DateTime($this->startedAt)]);
	}

	/**
	 * The end date is checked as it resolved at the start: a date given by an expression may turn out to be no date
	 * while the loop has nothing else to end it.
	 */
	private function hasOwnBound(): bool
	{
		return $this->getLimit() !== null || $this->deadline !== null || $this->hasCheck();
	}

	private function resetLoopState(): void
	{
		$this->iterationsStarted = 0;
		$this->startedAt = 0;
		$this->lastIterationStartedAt = null;
		$this->deadline = null;
		$this->exitRequested = false;
		$this->awaitingResume = false;
		$this->subscriptionId = 0;

		$this->setProperties([
			self::RETURN_ITERATION => null,
			self::RETURN_STARTED_AT => null,
			self::RETURN_LAST_ITERATION_AT => null,
		]);
	}

	/**
	 * One step of the loop: the check of the exit condition, and the body when the condition is not met.
	 *
	 * @return bool Whether the loop stays open.
	 */
	private function runStep(): bool
	{
		if (!$this->mayStartIteration())
		{
			return false;
		}

		$this->childFlowStarted = true;
		$this->setProperties([
			self::RETURN_ITERATION => $this->iterationsStarted + 1,
			self::RETURN_LAST_ITERATION_AT => new Value\DateTime(time()),
		]);

		$hasCheck = $this->hasCheck();
		if ($hasCheck)
		{
			$this->resetDocumentCache();
		}
		else
		{
			$this->beginIteration();
		}

		$startNames = $this->getStartActivityNames();
		if ($startNames && $this->executeByNames($this, $startNames))
		{
			return true;
		}

		return !$hasCheck && $this->completeIteration();
	}

	private function mayStartIteration(): bool
	{
		if ($this->deadline !== null && time() >= $this->deadline)
		{
			return false;
		}

		$root = $this->getRootActivity();

		return !($root instanceof IterationBudgetHolder && $root->isIterationBudgetExhausted());
	}

	private function beginIteration(): void
	{
		$this->iterationsStarted++;
		$this->lastIterationStartedAt = time();

		$root = $this->getRootActivity();
		if ($root instanceof IterationBudgetHolder)
		{
			$root->consumeIterationBudget();
		}
	}

	/**
	 * An iteration of the body is over: the loop either has used up its iterations or pauses before the next
	 * step.
	 *
	 * @return bool Whether the loop stays open.
	 */
	private function completeIteration(): bool
	{
		$limit = $this->getLimit();
		if ($limit !== null && $this->iterationsStarted >= $limit)
		{
			return false;
		}

		return $this->pause();
	}

	private function pause(): bool
	{
		$now = time();
		$wakeAt = $now + $this->getIntervalSeconds();
		if ($this->deadline !== null)
		{
			if ($this->deadline <= $now)
			{
				return false;
			}

			$wakeAt = min($wakeAt, $this->deadline);
		}

		/** @var CBPSchedulerService $schedulerService */
		$schedulerService = $this->workflow->getService('SchedulerService');
		if ($schedulerService->useMessengerTransport())
		{
			$schedulerService->sendResumeWorkflowMessage(
				$this->workflow->getInstanceId(),
				$this->name,
				max(0, CBPSchedulerService::calculateExpirationTime($wakeAt) - $now),
				ResumeWorkflowQueue::Delay,
			);
		}
		else
		{
			$this->subscriptionId = (int)$schedulerService->subscribeOnTime(
				$this->workflow->getInstanceId(),
				$this->name,
				$wakeAt,
			);

			if ($this->subscriptionId <= 0)
			{
				return false;
			}
		}

		$this->workflow->addEventHandler($this->name, $this);
		$this->awaitingResume = true;

		return true;
	}

	private function unsubscribe(): void
	{
		$this->awaitingResume = false;

		if ($this->subscriptionId > 0)
		{
			$this->workflow->getService('SchedulerService')?->unSubscribeOnTime($this->subscriptionId);
			$this->subscriptionId = 0;
		}

		$this->workflow?->removeEventHandler($this->name, $this);
	}

	/** @return int The status the loop closes with. */
	private function finish(): int
	{
		$this->unsubscribe();

		$this->setProperties([
			self::RETURN_ITERATION => $this->iterationsStarted,
			self::RETURN_LAST_ITERATION_AT =>
				$this->lastIterationStartedAt === null ? null : new Value\DateTime($this->lastIterationStartedAt),
		]);

		return CBPActivityExecutionStatus::Closed;
	}

	private function closeLoop(): void
	{
		if ($this->executionStatus === CBPActivityExecutionStatus::Executing)
		{
			$this->finish();
		}

		$this->workflow->closeActivity($this);
	}

	private function resetDocumentCache(): void
	{
		$documentService = $this->workflow->getService('DocumentService');
		if ($documentService instanceof CBPDocumentService)
		{
			$documentService->resetDocumentCache();
		}
	}

	private function hasCheck(): bool
	{
		$checkName = $this->getCheckName();

		return $checkName !== '' && $this->workflow->getActivityByName($checkName) !== null;
	}

	private function getCheckName(): string
	{
		$checkName = $this->getRawProperty(self::PARAM_CHECK_NAME);

		return is_string($checkName) ? $checkName : '';
	}

	/** @return list<string> */
	private function getBodyStartNames(): array
	{
		$names = $this->getRawProperty(self::PARAM_INPUT_NAMES);

		return array_values(array_filter((array)$names, static fn($name) => is_string($name) && $name !== ''));
	}

	/** Null - no limit of its own: the end date or the condition ends the loop, or the budget of the process. */
	private function getLimit(): ?int
	{
		$limit = $this->{self::PARAM_LIMIT};
		if (is_array($limit))
		{
			$limit = reset($limit);
		}

		return is_numeric($limit) ? max(1, (int)$limit) : null;
	}

	/** A value that is not a number of at least one whole unit waits one unit of the chosen kind. */
	private function getIntervalSeconds(): int
	{
		$seconds = $this->toSeconds($this->{self::PARAM_INTERVAL_VALUE}, $this->{self::PARAM_INTERVAL_UNIT});

		return $seconds > 0 ? $seconds : $this->getUnitSeconds($this->{self::PARAM_INTERVAL_UNIT});
	}

	/**
	 * Evaluated once, at the start of the loop. Null - no end date: the value is empty or is not a date, and the
	 * limit or the condition ends the loop; without either of them the loop is skipped.
	 */
	private function resolveEndAt(): ?int
	{
		$endAt = $this->getRawProperty(self::PARAM_END_AT);
		if ($endAt === null || $endAt === '' || $endAt === [])
		{
			return null;
		}

		$timestamp = (int)CBPHelper::makeTimestamp($this->parseValue($endAt, FieldType::DATETIME));

		return $timestamp > 0 ? $timestamp : null;
	}

	/** Whole units, as the standard delay counts them: the fraction is dropped. */
	private function toSeconds(mixed $value, mixed $unit): int
	{
		if (is_array($value))
		{
			$value = reset($value);
		}

		$units = is_numeric($value) ? (int)$value : 0;
		if ($units <= 0)
		{
			return 0;
		}

		return (int)min($units * $this->getUnitSeconds($unit), self::MAX_DURATION_SECONDS);
	}

	private function getUnitSeconds(mixed $unit): int
	{
		$unit = is_string($unit) ? mb_strtolower($unit) : self::DEFAULT_UNIT;

		return self::UNIT_SECONDS[$unit] ?? self::UNIT_SECONDS[self::DEFAULT_UNIT];
	}
}
