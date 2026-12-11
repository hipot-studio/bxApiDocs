<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\Mixins\ExternalEventSubscriptionTrait;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Copilot\AiQualityAssessment\Controller\AiQualityAssessmentController;
use Bitrix\Crm\Copilot\CallAssessment\CallAssessmentItem;
use Bitrix\Crm\Copilot\CallAssessment\CallAssessmentItemChecker;
use Bitrix\Crm\Copilot\CallAssessment\Controller\CopilotCallAssessmentController;
use Bitrix\Crm\Copilot\CallAssessment\ItemFactory;
use Bitrix\Crm\Copilot\ManualLaunch\LaunchPlanBuilder;
use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Dto\Scoring\SelectCallScoringScriptPayload;
use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;
use Bitrix\Crm\Integration\AI\ErrorCode as AIErrorCode;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Crm\Integration\AI\Model\EO_Queue;
use Bitrix\Crm\Integration\AI\Model\QueueTable;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Integration\AI\Operation\ScoreCallV2;
use Bitrix\Crm\Integration\AI\Operation\SelectCallScoreScript;
use Bitrix\Crm\Integration\AI\Operation\TranscribeCallRecording;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class CBPCrmGetCallAssessmentActivity extends CBPActivity implements IBPEventActivity, IBPActivityExternalEventListener, IBPConfigurableActivity
{
	use ExternalEventSubscriptionTrait;

	private const MODULE_ID = 'ai';
	private const QUEUE_JOB_SUCCESS = 'onQueueJobExecute';
	private const QUEUE_JOB_FAIL = 'onQueueJobFail';
	private const LISTEN_EVENTS = [
		self::QUEUE_JOB_SUCCESS,
		self::QUEUE_JOB_FAIL,
	];
	private const TIMEOUT_SECONDS = 1200;
	private const SCORING_RETRY_DELAY_SECONDS = 1;
	private const PHASE_SELECT_SCRIPT = 'selectScript';
	private const PHASE_SCORING = 'scoring';
	private const PHASE_WAIT_SCORING_SLOT = 'waitScoringSlot';
	private const PHASE_SCORING_RETRY = 'scoringRetry';
	private const WAIT_OUTCOME_PENDING = 'pending';
	private const WAIT_OUTCOME_DONE_SUCCESS = 'done_success';
	private const WAIT_OUTCOME_DONE_FAIL = 'done_fail';
	private const WAIT_OUTCOME_MISSING = 'missing';

	private string $phase = self::PHASE_SCORING;
	private ?int $jobId = null;
	private ?string $admittedJobHash = null;
	private ?int $admittedWaitStartedAt = null;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'CrmAiLaunch' => '',
			'CrmAiLaunchVersion' => 0,
			'CrmAiLaunchState' => '',
			'CrmAiLaunchTransportVersion' => 1,
			'CrmAiLaunchStarted' => 0,
			'AssessmentSettingsId' => [],
			'Transcription' => '',
			'ActivityId' => null,
			'UserId' => null,
			'LowBorder' => null,
			'HighBorder' => null,
			//return
			'CallQuality' => null,
		];

		$this->SetPropertiesTypes([
			'CrmAiLaunch' => ['Type' => FieldType::STRING],
			'CrmAiLaunchVersion' => ['Type' => FieldType::INT],
			'CrmAiLaunchState' => ['Type' => FieldType::STRING],
			'CrmAiLaunchTransportVersion' => ['Type' => FieldType::INT],
			'CrmAiLaunchStarted' => ['Type' => FieldType::INT],
			'AssessmentSettingsId' => [
				'Type' => FieldType::ENTITYSELECTOR,
			],
			'Transcription' => [
				'Type' => FieldType::STRING,
			],
			'ActivityId' => [
				'Type' => FieldType::INT,
			],
			'UserId' => [
				'Type' => FieldType::INT,
			],
			'LowBorder' => [
				'Type' => FieldType::INT,
			],
			'HighBorder' => [
				'Type' => FieldType::INT,
			],
			'CallQuality' => [
				'Type' => FieldType::INT,
			],
		]);
	}

	public function reInitialize(): void
	{
		parent::reInitialize();

		if (!$this->hasAdmittedLaunch())
		{
			$this->reInitializeEventSubscription();
			$this->phase = self::PHASE_SCORING;
			$this->jobId = null;
		}
	}

	public function cancel(): int
	{
		$this->unsubscribe($this);

		return CBPActivityExecutionStatus::Closed;
	}

	public function execute(): int
	{
		if (!Loader::includeModule('crm') || !Loader::includeModule('ai'))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		if ($this->hasAdmittedLaunch())
		{
			return $this->executeAdmitted();
		}

		if (!AIManager::isCallScoringV2Enabled())
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$activityId = (int)$this->ActivityId;
		if ($activityId <= 0)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$this->syncBordersWithScripts();

		return $this->executeSelectScript($activityId);
	}

	private function hasAdmittedLaunch(): bool
	{
		return (string)$this->CrmAiLaunch !== '' || (int)$this->CrmAiLaunchVersion !== 0
			|| ((string)$this->CrmAiLaunchState !== '' && !StepContext::isLegacyAnalyticsState($this->CrmAiLaunchState))
			|| (int)$this->CrmAiLaunchStarted !== 0
		;
	}

	private function restoreAdmittedContext(): ?StepContext
	{
		if (!is_string($this->CrmAiLaunch) || !is_string($this->CrmAiLaunchState))
		{
			return null;
		}
		$restored = StepContext::fromWorkflowState(
			$this->CrmAiLaunch, (int)$this->CrmAiLaunchVersion, $this->CrmAiLaunchState,
		);
		if (!$restored->isSuccess())
		{
			return null;
		}
		$context = $restored->getData()['context'];
		$validation = $context->validateLaunchSnapshot(ScoreCallV2::class, (int)$this->CrmAiLaunchStarted === 0);
		$owner = $this->workflow->getInstanceId() . ':' . $this->name;
		if (!$validation->isSuccess() || (int)$this->ActivityId !== $context->getActivityId()
			|| (int)$this->UserId !== $context->getUserId()
			|| ($context->getExtra('crmAiWorkflowOwner') !== null
				&& $context->getExtra('crmAiWorkflowOwner') !== $owner))
		{
			return null;
		}

		return $context->withExtra('crmAiWorkflowOwner', $owner);
	}

	private function executeAdmitted(): int
	{
		$context = $this->restoreAdmittedContext();
		if ($context === null)
		{
			$this->trackError('CRM_AI_UNSUPPORTED');

			return CBPActivityExecutionStatus::Closed;
		}
		$repository = JobRepository::getInstance();
		$transcription = $repository->getLaunchStepResult(TranscribeCallRecording::class, $context);
		if ($transcription === null)
		{
			$this->trackError('CRM_AI_RESULT_CHANGED');

			return CBPActivityExecutionStatus::Closed;
		}
		$this->CrmAiLaunchState = $context->getWorkflowState();
		$readyScore = $repository->getLaunchStepResult(ScoreCallV2::class, $context);
		if ($this->jobId === null && $readyScore !== null)
		{
			$this->jobId = $readyScore->getJobId();
			$this->AssessmentSettingsId = [$context->getEffectiveAssessmentSettingsId()];
			$this->fillCallQuality();

			return CBPActivityExecutionStatus::Closed;
		}
		if ((int)$this->CrmAiLaunchStarted === 0)
		{
			$this->syncBordersWithScripts();
		}
		if ($this->jobId !== null)
		{
			$result = $repository->getLaunchResultById($this->jobId);
			if ($result === null || $this->admittedJobHash === null
				|| $repository->getLaunchJobHash($this->jobId) !== $this->admittedJobHash)
			{
				$this->trackError('CRM_AI_RESULT_CHANGED');

				return CBPActivityExecutionStatus::Closed;
			}
			if ($result->isPending())
			{
				return CBPActivityExecutionStatus::Executing;
			}
			if (!$result->isSuccess() || $result->getUserId() !== $context->getUserId()
				|| $result->getTarget()?->getEntityTypeId() !== CCrmOwnerType::Activity
				|| $result->getTarget()?->getEntityId() !== $context->getActivityId()
				|| !in_array($result->getTypeId(), [SelectCallScoreScript::TYPE_ID, ScoreCallV2::TYPE_ID], true))
			{
				return CBPActivityExecutionStatus::Closed;
			}
			$completed = $context->getExtra('crmAiCompletedResults', []);
			$completed[$result->getTypeId()] = [
				'jobId' => $result->getJobId(), 'fingerprint' => LaunchPlanBuilder::fingerprint($result),
			];
			$context = $context->withExtra('crmAiCompletedResults', $completed);
			if ($result->getTypeId() === SelectCallScoreScript::TYPE_ID)
			{
				$validation = $context->validateLaunchSnapshot(SelectCallScoreScript::class);
				if (!$validation->isSuccess())
				{
					return CBPActivityExecutionStatus::Closed;
				}
				$context = $context->withExtra('crmAiSelectedResult', [
					'jobId' => $this->jobId, 'hash' => $this->admittedJobHash,
					'fingerprint' => $completed[SelectCallScoreScript::TYPE_ID]['fingerprint'],
					'runId' => $validation->getData()['snapshot']->toArray()['runId'],
				]);
			}

			$this->CrmAiLaunchState = $context->getWorkflowState();
			if ($result->getTypeId() === ScoreCallV2::TYPE_ID)
			{
				$this->AssessmentSettingsId = [$context->getEffectiveAssessmentSettingsId()];
				$this->fillCallQuality();

				return CBPActivityExecutionStatus::Closed;
			}
			$this->jobId = null;
			$this->admittedJobHash = null;
		}
		$scriptId = $context->getEffectiveAssessmentSettingsId();
		$completed = $context->getExtra('crmAiCompletedResults', []);
		if ($scriptId === null && isset($completed[SelectCallScoreScript::TYPE_ID]))
		{
			$this->trackError('CRM_AI_RESULT_CHANGED');

			return CBPActivityExecutionStatus::Closed;
		}
		$typeId = $scriptId === null ? SelectCallScoreScript::TYPE_ID : ScoreCallV2::TYPE_ID;
		$operation = $scriptId === null ? SelectCallScoreScript::class : ScoreCallV2::class;
		$validation = $context->validateLaunchSnapshot($operation, (int)$this->CrmAiLaunchStarted === 0);
		if (!$validation->isSuccess())
		{
			$this->trackError($validation->getError()?->getCode() ?? 'CRM_AI_UNSUPPORTED');

			return CBPActivityExecutionStatus::Closed;
		}
		$pending = $repository->getPendingJobByActivity($context->getActivityId(), $typeId);
		if ($pending !== null)
		{
			$saved = $repository->getLaunchContextByJobId($pending->getId());
			$savedContext = $saved->isSuccess() ? $saved->getData()['context'] : null;
			if ($savedContext === null || $savedContext->getLaunchSnapshot() !== $context->getLaunchSnapshot()
				|| $savedContext->getExtra('crmAiWorkflowOwner') !== $context->getExtra('crmAiWorkflowOwner'))
			{
				$this->trackError('CRM_AI_RESULT_CHANGED');

				return CBPActivityExecutionStatus::Closed;
			}
			$jobId = $pending->getId();
		}
		else
		{
			$text = $transcription->getPayload()?->transcription ?? '';
			if ($scriptId === null)
			{
				$candidates = ItemFactory::getCandidateIdsByActivityId(
					$context->getActivityId(), requireScoringCriteria: true,
				);
				if ($candidates === [])
				{
					return CBPActivityExecutionStatus::Closed;
				}
				$result = AIManager::launchSelectCallScoringScript(
					$context->getActivityId(), $text, $context->getUserId(),
					assessmentSettingsIds: $candidates, launchContext: $context,
				);
			}
			else
			{
				$entity = CopilotCallAssessmentController::getInstance()->getById($scriptId);
				$checker = CallAssessmentItemChecker::getInstance()
					->setItem($entity === null ? null : CallAssessmentItem::createFromEntity($entity))
					->run()
				;
				if (!$checker->isSuccess())
				{
					$this->trackError($checker->getError()->getMessage());

					return CBPActivityExecutionStatus::Closed;
				}
				$result = AIManager::launchScoreCallV2(
					$context->getActivityId(), $text, $scriptId, $context->getUserId(), launchContext: $context,
				);
			}
			if (!$result->isSuccess() || $result->getJobId() === null)
			{
				foreach ($result->getErrors() as $error)
				{
					$this->trackError($error->getMessage());
				}

				return CBPActivityExecutionStatus::Closed;
			}
			$jobId = $result->getJobId();
		}
		$saved = $repository->getLaunchContextByJobId($jobId);
		$savedContext = $saved->isSuccess() ? $saved->getData()['context'] : null;
		if ($savedContext === null || $savedContext->getLaunchSnapshot() !== $context->getLaunchSnapshot()
			|| $savedContext->getExtra('crmAiWorkflowOwner') !== $context->getExtra('crmAiWorkflowOwner'))
		{
			$this->trackError('CRM_AI_UNSUPPORTED');

			return CBPActivityExecutionStatus::Closed;
		}
		$this->jobId = $jobId;
		$this->admittedJobHash = $repository->getLaunchJobHash($jobId);
		$this->admittedWaitStartedAt = time();
		$this->phase = $scriptId === null ? self::PHASE_SELECT_SCRIPT : self::PHASE_SCORING;
		$this->CrmAiLaunchStarted = 1;
		$this->subscribeOnExternalEvents(
			self::MODULE_ID, self::LISTEN_EVENTS, $this->loadJobById($jobId)->getHash(), self::TIMEOUT_SECONDS,
		);
		$this->workflow->addEventHandler($this->name, $this);
		$repository->cleanRuntimeCache();
		$fresh = $repository->getLaunchResultById($jobId);
		if ($fresh !== null && !$fresh->isPending())
		{
			$this->unsubscribe($this);

			return $this->executeAdmitted();
		}

		return CBPActivityExecutionStatus::Executing;
	}

	private function executeSelectScript(int $activityId): int
	{
		if ($this->getAssessmentSettingsId() !== null)
		{
			return $this->executeScoring($activityId);
		}

		$pendingJob = JobRepository::getInstance()->getPendingJobByActivity($activityId, SelectCallScoreScript::TYPE_ID);
		if ($pendingJob === null)
		{
			$candidateIds = $this->resolveCandidateAssessmentSettingsIds($activityId);
			if (count($candidateIds) === 1)
			{
				// nothing left to choose between, so the call does not pay for a selector request
				$this->AssessmentSettingsId = $candidateIds;

				return $this->executeScoring($activityId);
			}

			$launchResult = $this->launchSelectScript($activityId, $candidateIds);
			$jobId = $launchResult?->getJobId();
			if ($jobId === null)
			{
				return CBPActivityExecutionStatus::Closed;
			}
		}
		else
		{
			$jobId = $pendingJob->getId();
		}

		$this->phase = self::PHASE_SELECT_SCRIPT;

		$outcome = $this->subscribeAndWaitForJob($jobId, SelectCallScoreScript::TYPE_ID);

		if ($outcome === self::WAIT_OUTCOME_PENDING)
		{
			return CBPActivityExecutionStatus::Executing;
		}

		if ($outcome === self::WAIT_OUTCOME_DONE_SUCCESS)
		{
			return $this->executeScoring($activityId);
		}

		if ($outcome === self::WAIT_OUTCOME_MISSING && !empty($this->AssessmentSettingsId))
		{
			return $this->executeScoring($activityId);
		}

		return CBPActivityExecutionStatus::Closed;
	}

	private function executeScoring(int $activityId): int
	{
		$pendingJob = JobRepository::getInstance()->getPendingJobByActivity($activityId, ScoreCallV2::TYPE_ID);
		if ($pendingJob === null)
		{
			$this->phase = self::PHASE_SCORING;
			$launchResult = $this->launchScoring($activityId);
			$jobId = $launchResult?->getJobId();
			if ($jobId === null)
			{
				return CBPActivityExecutionStatus::Closed;
			}
		}
		else
		{
			$this->phase = $this->isScoringJobForCurrentAssessment($pendingJob)
				? self::PHASE_SCORING
				: self::PHASE_WAIT_SCORING_SLOT;
			$jobId = $pendingJob->getId();
		}

		$outcome = $this->subscribeAndWaitForJob($jobId, ScoreCallV2::TYPE_ID);

		return $outcome === self::WAIT_OUTCOME_PENDING
			? CBPActivityExecutionStatus::Executing
			: CBPActivityExecutionStatus::Closed;
	}

	private function isScoringJobForCurrentAssessment(EO_Queue $job): bool
	{
		$assessmentSettingsId = $this->getAssessmentSettingsId();

		return $assessmentSettingsId !== null
			&& JobRepository::getInstance()->getCallAssessmentSettingsIdByJob($job) === $assessmentSettingsId;
	}

	// @todo need use new api
	private function launchScoring(int $activityId): ?\Bitrix\Crm\Integration\AI\Result
	{
		if (!AIManager::isAiCallProcessingEnabled())
		{
			$this->trackError(ErrorCode::getFeatureDisabledError()->getMessage());

			return null;
		}

		if (!AIManager::isEnabledInGlobalSettings(GlobalSetting::CallAssessment))
		{
			$this->trackError(
				AIErrorCode::getAIDisabledError([
					'sliderCode' => Scenario::CALL_SCORING_SCENARIO_SLIDER_CODE,
				])->getMessage(),
			);

			return null;
		}

		$assessmentSettingsId = $this->getAssessmentSettingsId();
		if ($assessmentSettingsId === null)
		{
			return null;
		}

		$entity = CopilotCallAssessmentController::getInstance()->getById($assessmentSettingsId);
		if ($entity === null)
		{
			$this->trackError(ErrorCode::getNotFoundError()->getMessage());

			return null;
		}

		$item = CallAssessmentItem::createFromEntity($entity);
		$checkerResult = CallAssessmentItemChecker::getInstance()
			->setItem($item)
			->run()
		;

		if (!$checkerResult->isSuccess())
		{
			$this->trackError($checkerResult->getError()->getMessage());

			return null;
		}

		$transcription = (string)$this->Transcription;
		if ($transcription === '')
		{
			$this->trackError('Transcription is empty');

			return null;
		}

		$launchResult = AIManager::launchScoreCallV2(
			$activityId,
			$transcription,
			$assessmentSettingsId,
			$this->getUserId(),
			analyticsSource: StepContext::isLegacyAnalyticsState($this->CrmAiLaunchState)
				? Dictionary::ELEMENT_DROP_MENU : null,
		);

		if (!$launchResult->isSuccess() || $launchResult->getJobId() === null)
		{
			foreach ($launchResult->getErrors() as $error)
			{
				$this->trackError($error->getMessage());
			}

			return null;
		}

		return $launchResult;
	}

	/**
	 * Candidates the script selector may choose between. An explicit list configured in the template wins -
	 * it is the choice of the user. Otherwise CRM decides which settings are admissible for this call, so
	 * the selector never sees a setting the client type or the call type has already ruled
	 * out, and never has to guess among all the scripts of the portal either.
	 *
	 * @return int[]
	 */
	private function resolveCandidateAssessmentSettingsIds(int $activityId): array
	{
		$configuredIds = $this->getAssessmentSettingsIds();
		if (!empty($configuredIds))
		{
			return $configuredIds;
		}

		return ItemFactory::getCandidateIdsByActivityId(
			$activityId,
			requireScoringCriteria: true,
		);
	}

	/**
	 * @param int[] $candidateIds
	 */
	// @todo need use new api
	private function launchSelectScript(int $activityId, array $candidateIds): ?\Bitrix\Crm\Integration\AI\Result
	{
		if (empty($candidateIds))
		{
			// scoring a call by whatever script the selector finds is worse than not scoring it: the report
			// would be built on criteria this call was never meant to be measured by
			$this->trackError('No call assessment setting is admissible for this call');

			return null;
		}

		$itemIdentifier = new ItemIdentifier(CCrmOwnerType::Activity, $activityId);
		$typeId = SelectCallScoreScript::TYPE_ID;
		QueueTable::deleteByItem($itemIdentifier, $typeId);

		$launchResult = AIManager::launchSelectCallScoringScript(
			$activityId,
			(string)$this->Transcription,
			$this->getUserId(),
			assessmentSettingsIds: $candidateIds,
			analyticsSource: StepContext::isLegacyAnalyticsState($this->CrmAiLaunchState)
				? Dictionary::ELEMENT_DROP_MENU : null,
		);

		if (!$launchResult->isSuccess() || $launchResult->getJobId() === null)
		{
			foreach ($launchResult->getErrors() as $error)
			{
				$this->trackError($error->getMessage());
			}

			return null;
		}

		return $launchResult;
	}

	private function getUserId(): int
	{
		return $this->UserId;
	}

	private function syncBordersWithScripts(): void
	{
		if (!is_numeric($this->LowBorder) || !is_numeric($this->HighBorder))
		{
			return;
		}

		CopilotCallAssessmentController::getInstance()->syncBordersToAll(
			(int)$this->LowBorder,
			(int)$this->HighBorder,
		);
	}

	private function getAssessmentSettingsId(): ?int
	{
		$assessmentSettingsIds = $this->getAssessmentSettingsIds();

		return count($assessmentSettingsIds) === 1 ? $assessmentSettingsIds[0] : null;
	}

	private function getAssessmentSettingsIds(): array
	{
		if (!is_array($this->AssessmentSettingsId))
		{
			return [];
		}

		$assessmentSettingsIds = array_map('intval', $this->AssessmentSettingsId);
		$assessmentSettingsIds = array_filter($assessmentSettingsIds, static fn(int $id): bool => $id > 0);

		return array_values(array_unique($assessmentSettingsIds));
	}

	public function subscribe(IBPActivityExternalEventListener $eventHandler): void
	{
		if ($this->eventSubscriptionHash === null)
		{
			throw new \LogicException(
				static::class . '::subscribe() called before event subscription hash was initialized.'
				. ' Use subscribeAndWaitForJob()/subscribeAndWait() to start the subscription.',
			);
		}

		if ($this->hasAdmittedLaunch())
		{
			$context = $this->restoreAdmittedContext();
			$job = $this->jobId === null ? null : $this->loadJobById($this->jobId);
			if ($context === null || $job === null
				|| $job->getHash() !== $this->admittedJobHash
				|| ($this->phase !== self::PHASE_SCORING_RETRY && $job->getHash() !== $this->eventSubscriptionHash))
			{
				throw new \LogicException('CRM_AI_UNSUPPORTED');
			}
		}

		$this->subscribeOnExternalEvents(
			self::MODULE_ID,
			self::LISTEN_EVENTS,
			$this->eventSubscriptionHash,
			self::TIMEOUT_SECONDS,
		);
		$this->workflow->addEventHandler($this->name, $eventHandler);
	}

	public function unsubscribe(IBPActivityExternalEventListener $eventHandler): void
	{
		$this->unsubscribeFromExternalEvents(self::MODULE_ID, self::LISTEN_EVENTS);
		$this->workflow->removeEventHandler($this->name, $eventHandler);
	}

	public function onExternalEvent($arEventParameters = []): void
	{
		if ($this->isExternalEventIrrelevant($arEventParameters, self::LISTEN_EVENTS))
		{
			return;
		}

		if (!Loader::includeModule('crm') || !Loader::includeModule('ai'))
		{
			$this->trackError('Required modules crm and ai are not available');
			$this->unsubscribe($this);
			$this->workflow->cancelActivity($this);

			return;
		}

		if ($this->hasAdmittedLaunch())
		{
			if ($this->restoreAdmittedContext() === null
				|| $this->admittedWaitStartedAt === null
				|| time() - $this->admittedWaitStartedAt >= self::TIMEOUT_SECONDS
				|| ($this->isExternalEventTimeout($arEventParameters) && $this->phase !== self::PHASE_SCORING_RETRY))
			{
				$this->unsubscribe($this);
				$this->workflow->cancelActivity($this);

				return;
			}
			$this->unsubscribe($this);
			$status = $this->executeAdmitted();
			if ($status === CBPActivityExecutionStatus::Closed)
			{
				$this->workflow->closeActivity($this);
			}
			elseif ($this->eventSubscriptionHash === null && $this->jobId !== null
				&& JobRepository::getInstance()->getLaunchResultById($this->jobId)?->isPending())
			{
				$this->scheduleScoringRetry();
			}

			return;
		}

		if ($this->phase === self::PHASE_SCORING_RETRY)
		{
			if ($this->isExternalEventTimeout($arEventParameters))
			{
				$this->unsubscribe($this);
				$result = $this->executeScoring((int)$this->ActivityId);
				if ($result === CBPActivityExecutionStatus::Closed)
				{
					$this->workflow->closeActivity($this);
				}
			}

			return;
		}

		if ($this->isExternalEventTimeout($arEventParameters))
		{
			$this->trackError(
				$this->phase === self::PHASE_SELECT_SCRIPT
					? 'Script selection operation timed out'
					: 'Scoring operation timed out',
			);
			$this->unsubscribe($this);
			$this->workflow->cancelActivity($this);

			return;
		}

		$eventName = $arEventParameters['eventName'] ?? '';
		if ($this->phase === self::PHASE_WAIT_SCORING_SLOT)
		{
			$this->unsubscribe($this);
			$this->scheduleScoringRetry();

			return;
		}

		if ($this->phase === self::PHASE_SELECT_SCRIPT)
		{
			$this->handleSelectScriptEvent($eventName, $arEventParameters);

			return;
		}

		if ($eventName === self::QUEUE_JOB_SUCCESS)
		{
			$aiResult = $this->extractEventObject($arEventParameters, \Bitrix\AI\Result::class);
			if ($aiResult !== null)
			{
				$this->CallQuality = ScoreCallV2::extractAssessmentFromAIResult($aiResult);
				if ($this->CallQuality === null)
				{
					$this->fillCallQuality();
				}
			}
			else
			{
				$this->trackError('Unexpected empty scoring result');
			}
		}
		elseif ($eventName === self::QUEUE_JOB_FAIL)
		{
			$error = $this->extractEventError($arEventParameters);
			if ($error instanceof \Bitrix\Main\Error)
			{
				$this->trackError($error->getMessage());
			}
			$this->unsubscribe($this);
			$this->workflow->cancelActivity($this);

			return;
		}

		$this->unsubscribe($this);
		$this->workflow->closeActivity($this);
	}

	private function scheduleScoringRetry(): void
	{
		$this->phase = self::PHASE_SCORING_RETRY;
		$retryHash = 'score_retry_' . md5(
			$this->workflow->getInstanceId()
			. ':' . $this->name
			. ':' . (int)$this->ActivityId
			. ':' . ($this->getAssessmentSettingsId() ?? 0),
		);
		$this->subscribeOnExternalEvents(
			self::MODULE_ID,
			self::LISTEN_EVENTS,
			$retryHash,
			self::SCORING_RETRY_DELAY_SECONDS,
		);
		$this->workflow->addEventHandler($this->name, $this);
	}

	private function handleSelectScriptEvent(string $eventName, array $arEventParameters): void
	{
		if ($eventName === self::QUEUE_JOB_FAIL)
		{
			$error = $this->extractEventError($arEventParameters);
			if ($error instanceof \Bitrix\Main\Error)
			{
				$this->trackError($error->getMessage());
			}
			$this->unsubscribe($this);
			$this->workflow->cancelActivity($this);

			return;
		}

		$activityId = (int)$this->ActivityId;
		$assessmentId = $this->extractAssessmentIdFromSelectScriptResult($arEventParameters);
		if ($assessmentId === null)
		{
			$this->trackError('Failed to determine assessment settings from AI');
			$this->unsubscribe($this);
			$this->workflow->cancelActivity($this);

			return;
		}

		$this->AssessmentSettingsId = [$assessmentId];
		$this->unsubscribe($this);

		$result = $this->executeScoring($activityId);
		if ($result === CBPActivityExecutionStatus::Closed)
		{
			$this->workflow->closeActivity($this);
		}
	}

	/**
	 * The AI result carried by the event is the primary source, because this activity is woken by the
	 * very ai:onQueueJobExecute event that CRM uses to persist the job result, and the handler order on
	 * that event is undefined. Reading the job row alone reports a not-yet-persisted PENDING row as a
	 * failed selection and cancels the whole workflow. The row stays as a fallback for a resume that
	 * carries no result object.
	 */
	private function extractAssessmentIdFromSelectScriptResult(array $arEventParameters = []): ?int
	{
		$aiResult = $this->extractEventObject($arEventParameters, \Bitrix\AI\Result::class);
		if ($aiResult instanceof \Bitrix\AI\Result)
		{
			$assessmentId = SelectCallScoreScript::extractScriptIdFromAIResult($aiResult);
			if ($assessmentId !== null)
			{
				return $assessmentId;
			}
		}

		if ($this->jobId === null)
		{
			return null;
		}

		$job = $this->loadJobById($this->jobId);
		if ($job === null)
		{
			return null;
		}

		$result = SelectCallScoreScript::constructResult($job);

		// PENDING carries neither payload nor errors, so isSuccess() is true for it: without this guard
		// it falls through to the payload read below and a timing problem is reported as a model failure.
		if ($result->isPending())
		{
			$this->trackError('Script selection job is still pending, its result cannot be read yet');

			return null;
		}

		if (!$result->isSuccess())
		{
			return null;
		}

		return $this->extractAssessmentIdFromPayload($result);
	}

	private function subscribeAndWaitForJob(int $jobId, int $typeId): string
	{
		$this->jobId = $jobId;

		$job = $this->loadJobById($jobId);
		if ($job === null)
		{
			if ($this->phase === self::PHASE_WAIT_SCORING_SLOT)
			{
				return $this->scheduleOwnScoringAfterSlotRelease();
			}

			return self::WAIT_OUTCOME_MISSING;
		}

		if ($job->requireExecutionStatus() !== QueueTable::EXECUTION_STATUS_PENDING)
		{
			if ($this->phase === self::PHASE_WAIT_SCORING_SLOT)
			{
				return $this->scheduleOwnScoringAfterSlotRelease();
			}

			return $this->processJobResult($job, $typeId);
		}

		$this->subscribeOnExternalEvents(
			self::MODULE_ID,
			self::LISTEN_EVENTS,
			$job->getHash(),
			self::TIMEOUT_SECONDS,
		);
		$this->workflow->addEventHandler($this->name, $this);

		// Re-check after subscribe to close the race window
		JobRepository::getInstance()->cleanRuntimeCache();

		$freshJob = $this->loadJobById($jobId);
		if ($freshJob === null)
		{
			$this->unsubscribe($this);
			if ($this->phase === self::PHASE_WAIT_SCORING_SLOT)
			{
				return $this->scheduleOwnScoringAfterSlotRelease();
			}

			return self::WAIT_OUTCOME_MISSING;
		}

		if ($freshJob->requireExecutionStatus() !== QueueTable::EXECUTION_STATUS_PENDING)
		{
			$this->unsubscribe($this);
			if ($this->phase === self::PHASE_WAIT_SCORING_SLOT)
			{
				return $this->scheduleOwnScoringAfterSlotRelease();
			}

			$outcome = $this->processJobResult($freshJob, $typeId);

			return $outcome;
		}

		return self::WAIT_OUTCOME_PENDING;
	}

	private function scheduleOwnScoringAfterSlotRelease(): string
	{
		$this->scheduleScoringRetry();

		return self::WAIT_OUTCOME_PENDING;
	}

	private function processJobResult(EO_Queue $job, int $typeId): string
	{
		if ($typeId === ScoreCallV2::TYPE_ID)
		{
			$result = ScoreCallV2::constructResult($job);
			if ($result->isPending())
			{
				return self::WAIT_OUTCOME_PENDING;
			}

			if ($result->isSuccess())
			{
				$this->fillCallQuality();

				return self::WAIT_OUTCOME_DONE_SUCCESS;
			}

			foreach ($result->getErrors() as $error)
			{
				$this->trackError($error->getMessage());
			}

			return self::WAIT_OUTCOME_DONE_FAIL;
		}

		if ($typeId === SelectCallScoreScript::TYPE_ID)
		{
			$result = SelectCallScoreScript::constructResult($job);
			if ($result->isPending())
			{
				return self::WAIT_OUTCOME_PENDING;
			}

			if ($result->isSuccess())
			{
				$assessmentId = $this->extractAssessmentIdFromPayload($result);
				if ($assessmentId === null)
				{
					$this->trackError('Failed to determine assessment settings from AI');

					return self::WAIT_OUTCOME_DONE_FAIL;
				}
				$this->AssessmentSettingsId = [$assessmentId];

				return self::WAIT_OUTCOME_DONE_SUCCESS;
			}

			foreach ($result->getErrors() as $error)
			{
				$this->trackError($error->getMessage());
			}

			return self::WAIT_OUTCOME_DONE_FAIL;
		}

		return self::WAIT_OUTCOME_PENDING;
	}

	private function loadJobById(int $jobId): ?EO_Queue
	{
		return QueueTable::query()
			->setSelect(['*'])
			->where('ID', $jobId)
			->fetchObject()
		;
	}

	private function fillCallQuality(): void
	{
		if ($this->getAssessmentSettingsId() === null || $this->jobId === null)
		{
			return;
		}

		$assessment = AiQualityAssessmentController::getInstance()
			->getByActivityIdAndJobId((int)$this->ActivityId, $this->jobId)
		;

		$this->CallQuality = isset($assessment['ASSESSMENT']) ? (int)$assessment['ASSESSMENT'] : null;
	}

	private function extractAssessmentIdFromPayload(\Bitrix\Crm\Integration\AI\Result $result): ?int
	{
		/** @var SelectCallScoringScriptPayload|null $payload */
		$payload = $result->getPayload();
		if ($payload === null)
		{
			return null;
		}

		$scriptId = $payload->scriptId;

		return empty($scriptId) ? null : $scriptId;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$options = self::getCallAssessmentList();

		return [
			'AssessmentSettingsId' => [
				'Name' => Loc::getMessage('CRM_GCAA_ITEM'),
				'FieldName' => 'AssessmentSettingsId',
				'Type' => FieldType::SELECT,
				'Multiple' => true,
				'Options' => $options,
				'Required' => false,
				'AllowSelection' => true,
			],
			'Transcription' => [
				'Name' => Loc::getMessage('CRM_GCAA_TRANSCRIPTION'),
				'FieldName' => 'Transcription',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'ActivityId' => [
				'Name' => Loc::getMessage('CRM_GCAA_ACTIVITY_ID'),
				'FieldName' => 'ActivityId',
				'Type' => FieldType::INT,
				'Required' => true,
			],
			'UserId' => [
				'Name' => Loc::getMessage('CRM_GCAA_USER_ID'),
				'FieldName' => 'UserId',
				'Type' => FieldType::INT,
				'Required' => true,
			],
			'LowBorder' => [
				'Name' => Loc::getMessage('CRM_GCAA_LOW_BORDER'),
				'FieldName' => 'LowBorder',
				'Type' => FieldType::INT,
				'Required' => false,
			],
			'HighBorder' => [
				'Name' => Loc::getMessage('CRM_GCAA_HIGH_BORDER'),
				'FieldName' => 'HighBorder',
				'Type' => FieldType::INT,
				'Required' => false,
			],
		];
	}

	private static function getCallAssessmentList(): array
	{
		static $cache = null;

		if ($cache !== null)
		{
			return $cache;
		}

		$items = CopilotCallAssessmentController::getInstance()->getList([
			'select' => ['ID', 'TITLE'],
			'filter' => [
				'IS_ENABLED' => 'Y',
				'!=CRITERIA.ID' => null,
			],
		])->collectValues();

		$cache = [];
		foreach ($items as $item)
		{
			$cache[(int)$item['ID']] = $item['TITLE'];
		}

		return $cache;
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$workflowTemplate,
		$workflowParameters,
		$workflowVariables,
		$currentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = '',
	): string|PropertiesDialog
	{
		if (!Loader::includeModule('crm'))
		{
			return '';
		}

		$dialog = new PropertiesDialog(
			__FILE__,
			[
				'documentType' => $documentType,
				'activityName' => $activityName,
				'workflowTemplate' => $workflowTemplate,
				'workflowParameters' => $workflowParameters,
				'workflowVariables' => $workflowVariables,
				'currentValues' => $currentValues,
				'formName' => $formName,
				'siteId' => $siteId,
			],
		);

		$dialog->setMap(static::getPropertiesMap($documentType));

		return $dialog;
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$arErrors,
	): bool
	{
		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		$map = static::getPropertiesMap($documentType);

		$properties = [];
		$errors = [];
		foreach ($map as $id => $property)
		{
			$value = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$property['FieldName'],
				$currentValues,
				$errors,
			);

			if (!empty($errors))
			{
				return false;
			}

			$properties[$id] = $value;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($workflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}
}
