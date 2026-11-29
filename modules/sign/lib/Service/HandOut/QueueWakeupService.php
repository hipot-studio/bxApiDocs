<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Agent\HandOut\IssueQueueAgent;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\Wizard\WizardOperationService;
use Bitrix\Sign\Type\HandOut\HandOutStatus;

/**
 * Wakes the hand-out queue when the signing service reports that an uploaded blank is ready.
 * The periodic agents remain the recovery path if this best-effort continuation is interrupted.
 */
class QueueWakeupService
{
	private const READY_LAYOUT_SETTLE_DELAY_MICROSECONDS = 250_000;

	private readonly HandOutDocumentService $handOutDocumentService;
	private readonly HandOutRepository $handOutRepository;
	private readonly \Closure $queueRunner;
	private readonly \Closure $automaticWizardResumer;
	private readonly \Closure $settleWaiter;
	private readonly \Closure $jobScheduler;
	private readonly \Closure $completedWizardResumer;

	public function __construct(
		?HandOutDocumentService $handOutDocumentService = null,
		?HandOutRepository $handOutRepository = null,
		?callable $queueRunner = null,
		?callable $automaticWizardResumer = null,
		?callable $settleWaiter = null,
		?callable $jobScheduler = null,
		?callable $completedWizardResumer = null,
	)
	{
		$this->handOutDocumentService = $handOutDocumentService
			?? Container::instance()->getHandOutDocumentService()
		;
		$this->handOutRepository = $handOutRepository ?? Container::instance()->getHandOutRepository();
		$this->queueRunner = $queueRunner === null
			? static fn(): string => IssueQueueAgent::run()
			: \Closure::fromCallable($queueRunner)
		;
		$this->automaticWizardResumer = $automaticWizardResumer === null
			? static fn(int $operationId): Main\Result =>
				(new WizardOperationService())->resumeAutomatically($operationId)
			: \Closure::fromCallable($automaticWizardResumer)
		;
		$this->settleWaiter = $settleWaiter === null
			? static function(): void {
				usleep(self::READY_LAYOUT_SETTLE_DELAY_MICROSECONDS);
			}
			: \Closure::fromCallable($settleWaiter)
		;
		$this->jobScheduler = $jobScheduler === null
			? static function(callable $job): void {
				Main\Application::getInstance()->addBackgroundJob($job);
			}
			: \Closure::fromCallable($jobScheduler)
		;
		$this->completedWizardResumer = $completedWizardResumer === null
			? static fn(int $operationId): Main\Result =>
				(new WizardOperationService())->resumeAfterHandOutCompletion($operationId)
			: \Closure::fromCallable($completedWizardResumer)
		;
	}

	public function continueAfterHandOutCompleted(Item\HandOut\HandOut $handOut): Main\Result
	{
		if ($handOut->status === HandOutStatus::Queued || (int)$handOut->wizardOperationId < 1)
		{
			return new Main\Result();
		}

		return ($this->completedWizardResumer)($handOut->wizardOperationId);
	}

	public function scheduleAfterReadyLayout(Item\Document $document): void
	{
		$handOutId = (int)$document->creationSourceEntityId;
		if (!$this->handOutDocumentService->isHandOutDocument($document) || $handOutId < 1)
		{
			return;
		}

		($this->jobScheduler)(function() use ($handOutId): void {
			// ReadyLayout is sent just before the signing service commits READY. The short wait closes
			// that race without delaying the callback response or replacing the periodic recovery agent.
			($this->settleWaiter)();
			($this->queueRunner)();
			$handOut = $this->handOutRepository->getById($handOutId);
			if ($handOut?->wizardOperationId !== null)
			{
				($this->automaticWizardResumer)($handOut->wizardOperationId);
			}
		});
	}
}
