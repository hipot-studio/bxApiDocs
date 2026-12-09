<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\ProcessControl;

use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuard;
use Bitrix\Bizproc\Internal\Service\ProcessControl\ProcessControlDispatcher;
use Bitrix\Bizproc\Internal\Service\ProcessControl\PublisherAccessChecker;
use Bitrix\Bizproc\Internal\Service\ProcessControl\RefusalLogger;
use Bitrix\Bizproc\Internal\Service\ProcessControl\SubscriptionRegistry;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlAccessDecision;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchResult;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The foundation of the process control nodes: the sources of the events dispatch them here, the scanners read
 * the subscribers and check the rights and the exclusions of their candidates in batches.
 */
class ProcessControlEventService
{
	private readonly SubscriptionRegistry $registry;
	private readonly ProcessControlDispatcher $dispatcher;
	private readonly PublisherAccessChecker $accessChecker;
	private readonly RefusalLogger $refusalLogger;
	private readonly LoopGuard $loopGuard;

	public function __construct()
	{
		$locator = ServiceLocator::getInstance();
		$this->registry = $locator->get(SubscriptionRegistry::class);
		$this->dispatcher = $locator->get(ProcessControlDispatcher::class);
		$this->accessChecker = $locator->get(PublisherAccessChecker::class);
		$this->refusalLogger = new RefusalLogger();
		$this->loopGuard = new LoopGuard();
	}

	/**
	 * Starts the handlers listening to the event, or tells why none was started. Joins the transaction of the
	 * caller; an error of a start is in the result, not thrown.
	 */
	public function dispatch(ProcessControlEvent $event): ProcessControlDispatchResult
	{
		return $this->dispatcher->dispatch($event);
	}

	/**
	 * @return list<int>|null the templates watched by some node of the kind; null - some node watches any
	 *     template, [] - nobody listens
	 */
	public function getSubscribedSourceTemplateIds(ProcessControlEventKind $kind): ?array
	{
		return $this->registry->getSubscribedSourceTemplateIds($kind);
	}

	/**
	 * @return list<ProcessControlSubscription> every published node of the kind
	 */
	public function getSubscriptions(ProcessControlEventKind $kind): array
	{
		return $this->registry->getAll($kind);
	}

	/**
	 * Whether the publishers of the handlers may still watch their sources, decided for the whole list.
	 *
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @param bool $logRefusals false when the caller logs by {@see self::logRefusal()} only what is new to it
	 * @return list<ProcessControlAccessDecision> a decision per subscription, in the order of the input
	 */
	public function checkPublisherAccess(array $subscriptions, bool $logRefusals = true): array
	{
		return $this->accessChecker->check($subscriptions, $logRefusals);
	}

	/**
	 * Writes a refusal to the log of the foundation.
	 *
	 * @param string $code a refusal code of {@see ProcessControlTrigger}
	 * @param array{
	 *     handlerTemplateId?: int,
	 *     triggerName?: ?string,
	 *     sourceWorkflowId?: ?string,
	 *     sourceTemplateId?: ?int,
	 *     kind?: ?string,
	 * } $context
	 */
	public function logRefusal(string $code, array $context): void
	{
		$this->refusalLogger->log($code, $context);
	}

	/**
	 * Whether the run of the loaded root is a process control handler or descends from one; no query.
	 */
	public function isRootLoopGuarded(\CBPActivity $root): bool
	{
		return $this->loopGuard->isGuarded($root);
	}

	public function isRunLoopGuarded(string $workflowId): bool
	{
		return $this->loopGuard->filterGuardedRuns([$workflowId]) !== [];
	}

	/**
	 * @param list<string> $workflowIds
	 * @return list<string> the guarded runs of the batch, in the order of the input, each once
	 */
	public function filterLoopGuarded(array $workflowIds): array
	{
		return $this->loopGuard->filterGuardedRuns($workflowIds);
	}

	/**
	 * The runs of the batch no event of theirs is dispatched for, with the reason: a test run or a debug first,
	 * then the marker against loops. A run without a stored instance is not in the answer. Nothing is logged.
	 *
	 * @param list<string> $workflowIds
	 * @return array<string, string> run id => {@see ProcessControlTrigger::EXCLUSION_DEBUG} or
	 *     {@see ProcessControlTrigger::REFUSAL_LOOP_PROTECTION}
	 */
	public function findExcludedRuns(array $workflowIds): array
	{
		return $this->loopGuard->findExcludedRuns($workflowIds);
	}
}
