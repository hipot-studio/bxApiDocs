<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlAccessDecision;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchEntry;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchResult;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchStatus;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Bizproc\Public\Feature\Node\ProcessControlNodesFlag;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Turns an event of a source template into starts of the handlers listening to it. An event is dropped as early
 * as it can be: the flag, the subscribers from the cache and the prefilter of their nodes, the exclusion of the run,
 * the marker against loops, the rights of the publishers and the claim of the nodes are all decided before anything
 * is started. A start a node puts off is scheduled instead ({@see DeferredHandlerStart}).
 *
 * Nothing here opens, commits or defers a transaction: the starts are written in the one of the caller, and an
 * error of a start is reported in the result instead of being thrown.
 */
class ProcessControlDispatcher
{
	/** @var array<string, class-string<BaseProcessControlTrigger>|null> the classes of the nodes by their type */
	private static array $triggerClasses = [];

	private readonly SubscriptionRegistry $registry;
	private readonly PublisherAccessChecker $accessChecker;

	/**
	 * @param ?PublisherAccessChecker $accessChecker null - the one of the process, it remembers the refusals
	 */
	public function __construct(
		?SubscriptionRegistry $registry = null,
		?PublisherAccessChecker $accessChecker = null,
		private readonly RunFieldsBuilder $fieldsBuilder = new RunFieldsBuilder(),
		private readonly RefusalLogger $refusalLogger = new RefusalLogger(),
		private readonly DeferredHandlerStart $deferredStart = new DeferredHandlerStart(),
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->registry = $registry ?? $locator->get(SubscriptionRegistry::class);
		$this->accessChecker = $accessChecker ?? $locator->get(PublisherAccessChecker::class);
	}

	public function dispatch(ProcessControlEvent $event): ProcessControlDispatchResult
	{
		if (!Feature::isEnabled(ProcessControlNodesFlag::class))
		{
			return ProcessControlDispatchResult::skipped(ProcessControlDispatchResult::SKIP_FLAG_OFF);
		}

		$subscriptions = $this->filterMatching($this->findSubscriptions($event), $event);
		if ($subscriptions === [])
		{
			return ProcessControlDispatchResult::skipped(ProcessControlDispatchResult::SKIP_NO_SUBSCRIBERS);
		}

		$entries = [];

		if ($event->isExcluded || $event->run?->isDebug)
		{
			foreach ($subscriptions as $subscription)
			{
				$entries[] = $this->makeEntry($subscription, ProcessControlDispatchStatus::Excluded);
			}

			return new ProcessControlDispatchResult(entries: $entries);
		}

		if ($event->run?->isLoopGuarded)
		{
			foreach ($subscriptions as $subscription)
			{
				$entries[] = $this->refuse($event, $subscription, ProcessControlTrigger::REFUSAL_LOOP_PROTECTION);
			}

			return new ProcessControlDispatchResult(entries: $entries);
		}

		$admitted = $this->claim($entries, $event, $this->admit($entries, $event, $subscriptions));
		if ($admitted !== [])
		{
			$fields = [...$event->payload, ...$this->fieldsBuilder->build($event)];
			$deferred = $this->defer($event, $admitted);
			foreach ($this->groupByStart($admitted, $subscriptions, $event) as $start)
			{
				$startAt = $this->findDeferredMoment($deferred, $start);
				$entries[] = $startAt === null
					? $this->start($start, $fields)
					: $this->scheduleStart($event, $start, $fields, $startAt)
				;
			}
		}

		return new ProcessControlDispatchResult(entries: $entries);
	}

	/**
	 * @return list<ProcessControlSubscription>
	 */
	private function findSubscriptions(ProcessControlEvent $event): array
	{
		$subscriptions = $this->registry->getSubscriptions($event->kind, $event->sourceTemplateId);
		$target = $event->target;
		if ($target === null)
		{
			return $subscriptions;
		}

		$addressed = [];
		foreach ($subscriptions as $subscription)
		{
			if (
				$subscription->handlerTemplateId === $target->handlerTemplateId
				&& $subscription->triggerName === $target->triggerName
			)
			{
				$addressed[] = $subscription;
			}
		}

		return $addressed;
	}

	/**
	 * The prefilter of the nodes ({@see BaseProcessControlTrigger::matchesEvent()}): a node the event does not
	 * concern is dropped silently, with no entry and no log, before the run and the rights are looked at. A node
	 * whose properties are unknown, or whose type is no node of the base, is kept; so is a node whose hook fails.
	 *
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @return list<ProcessControlSubscription>
	 */
	private function filterMatching(array $subscriptions, ProcessControlEvent $event): array
	{
		$matching = [];
		foreach ($subscriptions as $subscription)
		{
			if ($this->matches($subscription, $event))
			{
				$matching[] = $subscription;
			}
		}

		return $matching;
	}

	private function matches(ProcessControlSubscription $subscription, ProcessControlEvent $event): bool
	{
		if ($subscription->properties === null)
		{
			return true;
		}

		$class = $this->resolveTriggerClass($subscription->triggerType);
		if ($class === null)
		{
			return true;
		}

		try
		{
			return $class::matchesEvent($subscription->properties, $event);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return true;
		}
	}

	/**
	 * @return class-string<BaseProcessControlTrigger>|null the class of the node of the type, if it is one of the base
	 */
	protected function resolveTriggerClass(string $triggerType): ?string
	{
		if (array_key_exists($triggerType, self::$triggerClasses))
		{
			return self::$triggerClasses[$triggerType];
		}

		\CBPRuntime::getRuntime()->includeActivityFile($triggerType);
		$class = 'CBP' . $triggerType;

		return self::$triggerClasses[$triggerType]
			= class_exists($class) && is_subclass_of($class, BaseProcessControlTrigger::class) ? $class : null;
	}

	/**
	 * The right is asked for the source of the event only, not for every template the subscriptions watch.
	 *
	 * @param list<ProcessControlDispatchEntry> $entries the refusals are added here
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @return array<int, array{subscription: ProcessControlSubscription, publisherId: int}> by the index
	 */
	private function admit(array &$entries, ProcessControlEvent $event, array $subscriptions): array
	{
		$decisions = $this->accessChecker->check($subscriptions, false, $event->sourceTemplateId);

		$admitted = [];
		foreach ($subscriptions as $index => $subscription)
		{
			$decision = $decisions[$index] ?? null;
			if ($decision === null || !$decision->isAllowedFor($event->sourceTemplateId))
			{
				$entries[] = $this->refuse($event, $subscription, $this->getRefusal($decision));

				continue;
			}

			$admitted[$index] = ['subscription' => $subscription, 'publisherId' => (int)$decision->publisherId];
		}

		return $admitted;
	}

	/**
	 * The nodes of a class may claim the starts of the event ({@see BaseProcessControlTrigger::claimStarts()}):
	 * the hook is asked once per class, with the admitted handlers only, so a node dropped or refused before
	 * costs it nothing. A handler it refuses is refused for every admitted node of the class with the code of its
	 * answer; a handler it was not asked about is ignored, a failing hook is logged and refuses nobody.
	 *
	 * @param list<ProcessControlDispatchEntry> $entries the refusals are added here
	 * @param array<int, array{subscription: ProcessControlSubscription, publisherId: int}> $admitted
	 * @return array<int, array{subscription: ProcessControlSubscription, publisherId: int}> the claimed ones
	 */
	private function claim(array &$entries, ProcessControlEvent $event, array $admitted): array
	{
		$handlersByClass = [];
		foreach ($admitted as $item)
		{
			$subscription = $item['subscription'];
			$class = $this->resolveTriggerClass($subscription->triggerType);
			if ($class !== null)
			{
				$handlersByClass[$class][$subscription->handlerTemplateId] = true;
			}
		}

		$refusedByClass = [];
		foreach ($handlersByClass as $class => $handlers)
		{
			try
			{
				$answer = $class::claimStarts($event, array_keys($handlers));
				$refused = $this->readClaimAnswer($class, $answer, $handlers);
				if ($refused !== [])
				{
					$refusedByClass[$class] = $refused;
				}
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			}
		}

		if ($refusedByClass === [])
		{
			return $admitted;
		}

		foreach ($admitted as $index => $item)
		{
			$subscription = $item['subscription'];
			$class = $this->resolveTriggerClass($subscription->triggerType);
			$code = $class === null ? null : $refusedByClass[$class][$subscription->handlerTemplateId] ?? null;
			if ($code !== null)
			{
				$entries[] = $this->refuse($event, $subscription, $code);
				unset($admitted[$index]);
			}
		}

		return $admitted;
	}

	/**
	 * @param class-string<BaseProcessControlTrigger> $class
	 * @param array $answer the answer of {@see BaseProcessControlTrigger::claimStarts()}
	 * @param array<int, true> $handlers the handlers asked about
	 * @return array<int, string> the codes of the refusals by the refused handlers asked about
	 */
	private function readClaimAnswer(string $class, array $answer, array $handlers): array
	{
		$refused = [];
		foreach ($answer as $handlerId => $code)
		{
			if (!is_int($handlerId) || !isset($handlers[$handlerId]))
			{
				continue;
			}

			$refused[$handlerId] = is_string($code) && $code !== '' ? $code : null;
		}

		if (in_array(null, $refused, true))
		{
			$defaultCode = $class::getClaimRefusal();
			$refused = array_map(static fn(?string $code): string => $code ?? $defaultCode, $refused);
		}

		return $refused;
	}

	/**
	 * The nodes of a class may put the starts of the event off ({@see BaseProcessControlTrigger::deferStarts()}):
	 * the hook is asked once per class, with the claimed handlers only, after the claim, so the claim counts a
	 * deferred start once, at the event. A handler it was not asked about and a moment that is no positive integer
	 * are ignored, a failing hook is logged and defers nobody.
	 *
	 * @param array<int, array{subscription: ProcessControlSubscription, publisherId: int}> $admitted the claimed ones
	 * @return array<class-string<BaseProcessControlTrigger>, array<int, int>> the moments by the deferred handlers
	 */
	private function defer(ProcessControlEvent $event, array $admitted): array
	{
		$handlersByClass = [];
		foreach ($admitted as $item)
		{
			$subscription = $item['subscription'];
			$class = $this->resolveTriggerClass($subscription->triggerType);
			if ($class !== null)
			{
				$handlersByClass[$class][$subscription->handlerTemplateId] = true;
			}
		}

		$deferredByClass = [];
		foreach ($handlersByClass as $class => $handlers)
		{
			try
			{
				$answer = $class::deferStarts($event, array_keys($handlers));
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);

				continue;
			}

			foreach ($answer as $handlerId => $startAt)
			{
				if (is_int($handlerId) && isset($handlers[$handlerId]) && is_int($startAt) && $startAt > 0)
				{
					$deferredByClass[$class][$handlerId] = $startAt;
				}
			}
		}

		return $deferredByClass;
	}

	/**
	 * @param array<class-string<BaseProcessControlTrigger>, array<int, int>> $deferred
	 * @param array{handlerTemplateId: int, triggerType: string, triggerName: ?string, publisherId: int} $start
	 * @return ?int the moment of the start, null - at once
	 */
	private function findDeferredMoment(array $deferred, array $start): ?int
	{
		if ($deferred === [])
		{
			return null;
		}

		$class = $this->resolveTriggerClass($start['triggerType']);

		return $class === null ? null : $deferred[$class][$start['handlerTemplateId']] ?? null;
	}

	/**
	 * A deferred start is scheduled instead of being started; it is no refusal, so no line of the log is written.
	 * A start that cannot be scheduled is started at once.
	 *
	 * @param array{handlerTemplateId: int, triggerType: string, triggerName: ?string, publisherId: int} $start
	 */
	private function scheduleStart(
		ProcessControlEvent $event,
		array $start,
		array $fields,
		int $startAt,
	): ProcessControlDispatchEntry
	{
		try
		{
			$this->deferredStart->schedule(
				$event,
				$start['handlerTemplateId'],
				$start['triggerType'],
				$start['triggerName'],
				$start['publisherId'],
				$fields,
				$startAt,
			);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->start($start, $fields);
		}

		return new ProcessControlDispatchEntry(
			$start['handlerTemplateId'],
			$start['triggerName'],
			ProcessControlDispatchStatus::Deferred,
		);
	}

	private function getRefusal(?ProcessControlAccessDecision $decision): string
	{
		return $decision?->refusal ?? ProcessControlTrigger::REFUSAL_ACCESS_DENIED;
	}

	/**
	 * A handler whose every listening node is admitted is started once by the type of its nodes, the starter
	 * running each node whose own conditions take the event. A handler with a node refused, and an addressed
	 * event, start the admitted nodes by their names, so that a refused one is never started along.
	 *
	 * @param array<int, array{subscription: ProcessControlSubscription, publisherId: int}> $admitted
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @return list<array{handlerTemplateId: int, triggerType: string, triggerName: ?string, publisherId: int}>
	 */
	private function groupByStart(array $admitted, array $subscriptions, ProcessControlEvent $event): array
	{
		$listening = [];
		foreach ($subscriptions as $subscription)
		{
			$key = $subscription->handlerTemplateId . '|' . $subscription->triggerType;
			$listening[$key] = ($listening[$key] ?? 0) + 1;
		}

		$admittedCounts = [];
		foreach ($admitted as $item)
		{
			$key = $item['subscription']->handlerTemplateId . '|' . $item['subscription']->triggerType;
			$admittedCounts[$key] = ($admittedCounts[$key] ?? 0) + 1;
		}

		$starts = [];
		foreach ($admitted as $item)
		{
			$subscription = $item['subscription'];
			$key = $subscription->handlerTemplateId . '|' . $subscription->triggerType;
			$isWhole = $event->target === null && $admittedCounts[$key] === $listening[$key];
			$startKey = $isWhole ? $key : $key . '|' . $subscription->triggerName;

			$starts[$startKey] ??= [
				'handlerTemplateId' => $subscription->handlerTemplateId,
				'triggerType' => $subscription->triggerType,
				'triggerName' => $isWhole ? null : $subscription->triggerName,
				'publisherId' => $item['publisherId'],
			];
		}

		return array_values($starts);
	}

	/**
	 * @param array{handlerTemplateId: int, triggerType: string, triggerName: ?string, publisherId: int} $start
	 */
	private function start(array $start, array $fields): ProcessControlDispatchEntry
	{
		try
		{
			$startResult = $this->startHandler(
				$start['handlerTemplateId'],
				$start['triggerType'],
				$fields,
				$start['publisherId'],
				$start['triggerName'],
			);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return new ProcessControlDispatchEntry(
				$start['handlerTemplateId'],
				$start['triggerName'],
				ProcessControlDispatchStatus::Failed,
				errors: [$exception->getMessage()],
			);
		}

		$workflowIds = array_values(array_map('strval', $startResult->getWorkflowIds()));
		if ($workflowIds !== [])
		{
			return new ProcessControlDispatchEntry(
				$start['handlerTemplateId'],
				$start['triggerName'],
				ProcessControlDispatchStatus::Started,
				workflowIds: $workflowIds,
			);
		}

		return new ProcessControlDispatchEntry(
			$start['handlerTemplateId'],
			$start['triggerName'],
			ProcessControlDispatchStatus::NotStarted,
			errors: $startResult->getErrorMessages(),
		);
	}

	/**
	 * The handler is started by the queue of the starts, on behalf of its publisher, on the pseudo document of
	 * its own run.
	 */
	protected function startHandler(
		int $handlerTemplateId,
		string $triggerType,
		array $fields,
		int $publisherId,
		?string $triggerName,
	): StartResult
	{
		return Starter::getByScenario(Scenario::onEvent)
			->setTemplateIds([$handlerTemplateId])
			->setDelay(0)
			->addEvent($triggerType, [], $fields, \CBPDocumentEventType::Trigger, $publisherId, $triggerName)
			->start()
		;
	}

	private function refuse(
		ProcessControlEvent $event,
		ProcessControlSubscription $subscription,
		string $refusal,
	): ProcessControlDispatchEntry
	{
		$this->refusalLogger->log($refusal, [
			'handlerTemplateId' => $subscription->handlerTemplateId,
			'triggerName' => $subscription->triggerName,
			'sourceWorkflowId' => $event->run?->workflowId,
			'sourceTemplateId' => $event->sourceTemplateId,
			'kind' => $event->kind->value,
		]);

		return $this->makeEntry($subscription, ProcessControlDispatchStatus::Refused, $refusal);
	}

	private function makeEntry(
		ProcessControlSubscription $subscription,
		ProcessControlDispatchStatus $status,
		?string $refusal = null,
	): ProcessControlDispatchEntry
	{
		return new ProcessControlDispatchEntry(
			$subscription->handlerTemplateId,
			$subscription->triggerName,
			$status,
			$refusal,
		);
	}
}
