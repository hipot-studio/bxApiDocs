<?php

namespace Bitrix\Sign\Operation;

use Bitrix\Main;
use Bitrix\Main\ArgumentException;
use Bitrix\Sign\Contract;
use Psr\Log\LoggerInterface;
use Bitrix\Sign\Integration\CRM\Model\EventData;
use Bitrix\Sign\Item\Api\Document\Signing\StartRequest;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Operation;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Restriction;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Integration\Crm\EventHandlerService;
use Bitrix\Sign\Service\Sign\LegalLogService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\DocumentScenario;

class SigningStart implements Contract\Operation
{
	private const STATUS_EFFECT_BITS = [
		'module_event' => 1,
		'legal_log' => 2,
		'hr_message' => 4,
		'crm_status' => 8,
		'invite_cards' => 16,
		'pull' => 32,
		'chat' => 64,
		'analytics' => 128,
	];
	private const EFFECT_TIMELINE = 256;
	private const EFFECT_LEGAL_LOG = 512;
	private const EFFECT_REMINDER = 1024;
	private ?DocumentMutationContext $currentMutationContext;
	private ?\Closure $reminderStarter;

	public function __construct(
		private string $uid,
		private ?DocumentRepository $documentRepository = null,
		private ?EventHandlerService $eventHandlerService = null,
		private ?LegalLogService $legalLogService = null,
		private ?LoggerInterface $logger = null,
		private readonly ?DocumentMutationContext $mutationContext = null,
		private readonly ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
		private readonly ?\Bitrix\Sign\Service\Api\Document\SigningService $apiDocumentSigningService = null,
		?callable $reminderStarter = null,
	)
	{
		$this->documentRepository ??= Container::instance()->getDocumentRepository();
		$this->eventHandlerService ??= Container::instance()->getEventHandlerService();
		$this->legalLogService ??= Container::instance()->getLegalLogService();
		$this->logger = $logger ?? Container::instance()->getLogger('Operation');
		$this->currentMutationContext = $this->mutationContext;
		$this->reminderStarter = $reminderStarter !== null ? \Closure::fromCallable($reminderStarter) : null;
	}

	public function launch(): Main\Result
	{
		$result = new Main\Result();
		$document = $this->documentRepository->getByUid($this->uid);
		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}

		if ($this->isPhoneVerificationRequiredForDocument($document))
		{
			return $result->addError(new Main\Error('Phone verification is required'));
		}

		// allow old blanks without signUntil date
		if ($document->dateSignUntil !== null)
		{
			$validationResult = (new Operation\Document\Validation\ValidateDateSignUntil($document))->launch();

			if (!$validationResult->isSuccess())
			{
				return $result->addErrors($validationResult->getErrors());
			}
		}

		if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$check = $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
				$this->currentMutationContext,
				static fn(): Main\Result => new Main\Result(),
			);
			if (!$check->isSuccess())
			{
				return $check;
			}
		}

		$externalStartCompleted = $this->currentMutationContext?->kind === DocumentMutationContext::KIND_SIGNING_START
			&& $this->currentMutationContext->phase === DocumentMutationContext::PHASE_EXTERNAL_STARTED;
		if (!$externalStartCompleted)
		{
			try
			{
				$signingStartResponse = ($this->apiDocumentSigningService
					?? Container::instance()->getApiDocumentSigningService())
					->start(new StartRequest($this->uid))
				;
			}
			catch (\Throwable $exception)
			{
				if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
				{
					$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
				}

				throw $exception;
			}

			if (!$signingStartResponse->isSuccess())
			{
				return $result
					->addErrors($signingStartResponse->getErrors())
					->setData(['mutationSafeAbort' => true])
				;
			}
			$stageResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_SIGNING_START,
				DocumentMutationContext::PHASE_EXTERNAL_STARTED,
			);
			if (!$stageResult->isSuccess())
			{
				$this->markMutationUnknown();

				return $stageResult;
			}
		}

		$result = $this->currentMutationContext === null || $this->acceptedDocumentGuard === null
			? (new ChangeDocumentStatus($document, Type\DocumentStatus::SIGNING))->launch()
			: $this->advanceMutationStage(
				DocumentMutationContext::KIND_SIGNING,
				DocumentMutationContext::PHASE_LOCAL_STATUS_COMMITTED,
				function() use ($document): Main\Result {
					$current = $this->documentRepository->getById((int)$document->id);
					if ($current === null || $current->status !== Type\DocumentStatus::READY)
					{
						return (new Main\Result())->addError(new Main\Error('Document changed before signing start'));
					}
					$current->status = Type\DocumentStatus::SIGNING;
					$current->dateStatusChanged = new Main\Type\DateTime();

					return $this->documentRepository->update($current);
				},
			);
		if ($result->isSuccess())
		{
			if ($this->currentMutationContext !== null)
			{
				$statusEffects = (new ChangeDocumentStatus(
						$document,
						Type\DocumentStatus::SIGNING,
						persistedOldStatus: Type\DocumentStatus::READY,
						effectRunner: fn(string $name, callable $callback): Main\Result => $this->runStatusEffect(
							$name,
							$callback,
						),
					))->launch();
				if (!$statusEffects->isSuccess())
				{
					return $statusEffects;
				}
			}
			$timelineResult = $this->runMutationEffect(
				self::EFFECT_TIMELINE,
				function() use ($document): Main\Result {
					$this->sendEvents($document);

					return new Main\Result();
				},
			);
			if (!$timelineResult->isSuccess())
			{
				return $timelineResult;
			}
			$legalResult = $this->runMutationEffect(
				self::EFFECT_LEGAL_LOG,
				function() use ($document): Main\Result {
					$this->legalLogService->registerDocumentStart($document);

					return new Main\Result();
				},
			);
			if (!$legalResult->isSuccess())
			{
				return $legalResult;
			}
			$reminderStartResult = $this->runReminderEffect($document);
			if (!$reminderStartResult->isSuccess())
			{
				return $reminderStartResult;
			}
			$effectsResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_SIGNING,
				DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE,
			);
			if (!$effectsResult->isSuccess())
			{
				return $effectsResult;
			}
		}
		elseif ($externalStartCompleted || isset($signingStartResponse))
		{
			$this->markMutationUnknown();
		}

		return $result;
	}

	private function markMutationUnknown(): void
	{
		if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
		}
	}

	public function recoverPersistedStatusEffects(): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			return (new Main\Result())->addError(new Main\Error('Mutation context is required'));
		}
		$document = $this->documentRepository->getById($this->currentMutationContext->documentId);
		if ($document === null || $document->status !== Type\DocumentStatus::SIGNING)
		{
			return (new Main\Result())->addError(new Main\Error('Signing status is not persisted'));
		}
		foreach ([
			0 => fn(): Main\Result => (new ChangeDocumentStatus(
				$document,
				Type\DocumentStatus::SIGNING,
				persistedOldStatus: Type\DocumentStatus::READY,
				effectRunner: fn(string $name, callable $callback): Main\Result => $this->runStatusEffect(
					$name,
					$callback,
				),
			))->launch(),
			self::EFFECT_TIMELINE => function() use ($document): Main\Result {
				$this->sendEvents($document);

				return new Main\Result();
			},
			self::EFFECT_LEGAL_LOG => function() use ($document): Main\Result {
				$this->legalLogService->registerDocumentStart($document);

				return new Main\Result();
			},
			self::EFFECT_REMINDER => fn(): Main\Result => $this->startReminder($document),
		] as $effect => $callback)
		{
			$result = match ($effect)
			{
				0 => $callback(),
				self::EFFECT_REMINDER => $this->runReminderEffect($document),
				default => $this->runMutationEffect($effect, $callback),
			};
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		return $this->advanceMutationStage(
			DocumentMutationContext::KIND_SIGNING,
			DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE,
		);
	}

	private function runReminderEffect(Document $document): Main\Result
	{
		$result = $this->runMutationEffect(
			self::EFFECT_REMINDER,
			fn(): Main\Result => $this->startReminder($document),
			false,
		);
		if ($result->isSuccess())
		{
			return $result;
		}

		$message = "Failed to start reminder for document: {{documentId}}. Result errors: "
			. implode('|| ', $result->getErrorMessages());
		$this->logger->error($message, ['documentId' => $document->id]);

		return new Main\Result();
	}

	private function startReminder(Document $document): Main\Result
	{
		if ($this->reminderStarter !== null)
		{
			$result = ($this->reminderStarter)($document);

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		return (new Operation\Member\Reminder\Start($document))->launch();
	}

	private function runStatusEffect(string $name, callable $callback): Main\Result
	{
		$effect = self::STATUS_EFFECT_BITS[$name] ?? null;
		if ($effect === null)
		{
			return (new Main\Result())->addError(new Main\Error('Unknown status effect'));
		}

		return $this->runMutationEffect(
			$effect,
			$callback,
			!in_array($name, ['crm_status', 'invite_cards', 'pull', 'analytics'], true),
		);
	}

	private function runMutationEffect(int $effect, callable $callback, bool $reserveBefore = true): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}
		$mask = (int)($this->currentMutationContext->details['effectsMask'] ?? 0);
		if (($mask & $effect) === $effect)
		{
			return new Main\Result();
		}
		if ($reserveBefore)
		{
			$reservation = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$this->currentMutationContext,
				['effectsMask' => $mask | $effect],
			);
			if (!$reservation->isSuccess())
			{
				return $reservation;
			}
			$this->currentMutationContext = $reservation->getData()['context'];
		}
		$result = $callback();
		$result = $result instanceof Main\Result ? $result : new Main\Result();
		if (!$result->isSuccess() || $reserveBefore)
		{
			return $result;
		}
		$reservation = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
			$this->currentMutationContext,
			['effectsMask' => $mask | $effect],
		);
		if ($reservation->isSuccess())
		{
			$this->currentMutationContext = $reservation->getData()['context'];
		}

		return $reservation;
	}

	private function advanceMutationStage(string $kind, string $phase, ?callable $callback = null): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			$result = $callback === null ? new Main\Result() : $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		$result = $this->acceptedDocumentGuard->transitionDocumentMutationStage(
			$this->currentMutationContext,
			$kind,
			$phase,
			$callback,
		);
		if ($result->isSuccess() && ($result->getData()['context'] ?? null) instanceof DocumentMutationContext)
		{
			$this->currentMutationContext = $result->getData()['context'];
		}

		return $result;
	}

	private function sendEvents(Document $document): void
	{
		$eventData = new EventData();
		$eventData->setEventType(EventData::TYPE_ON_STARTED)
			->setDocumentItem($document)
			// the signing is started by the author of the document
			->setInitiatorUserId($document->createdById)
		;

		try
		{
			$this->eventHandlerService->createTimelineEvent($eventData);
		}
		catch (ArgumentException|Main\ArgumentOutOfRangeException $e)
		{
		}
	}

	private function isPhoneVerificationRequiredForDocument(Document $document): bool
	{
		return
			DocumentScenario::isB2bScenarioByDocument($document)
			&& Restriction::isPhoneVerificationRequiredForB2b();
	}
}
