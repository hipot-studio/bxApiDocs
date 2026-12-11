<?php

namespace Bitrix\Crm\Controller\Timeline;

use Bitrix\Crm\Activity\Mail\CopilotThreadCollector;
use Bitrix\Crm\Activity\Mail\Message;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\Activity\Provider\OpenLine;
use Bitrix\Crm\Badge\Badge;
use Bitrix\Crm\Controller\Copilot\CallQualityAssessment;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Controller\Timeline\Trait\CopilotResponseLoader;
use Bitrix\Crm\Copilot\AiQualityAssessment\Controller\AiQualityAssessmentController;
use Bitrix\Crm\Copilot\AiQualityAssessment\ViewModeEnum;
use Bitrix\Crm\Copilot\CallAssessment\CallAssessmentItemChecker;
use Bitrix\Crm\Copilot\CallAssessment\ItemFactory;
use Bitrix\Crm\Copilot\CallAssessment\PromptsChecker;
use Bitrix\Crm\Copilot\ManualLaunch\AccessGuard;
use Bitrix\Crm\Copilot\ManualLaunch\Admission;
use Bitrix\Crm\Copilot\ManualLaunch\Availability;
use Bitrix\Crm\Copilot\Pipeline\PipelineExecutor;
use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Copilot\PullManager;
use Bitrix\Crm\Entity\EntityEditorOptionBuilder;
use Bitrix\Crm\Entity\FieldDataProvider;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Dto\FillItemFieldsFromCallTranscriptionPayload;
use Bitrix\Crm\Integration\AI\Dto\MultipleFieldFillPayload;
use Bitrix\Crm\Integration\AI\Dto\Scoring\ScoreCallV2Payload;
use Bitrix\Crm\Integration\AI\Dto\SingleFieldFillPayload;
use Bitrix\Crm\Integration\AI\ErrorCode as AIErrorCode;
use Bitrix\Crm\Integration\AI\Feedback;
use Bitrix\Crm\Integration\AI\Field\MultipleValueMerger;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Crm\Integration\AI\Model\QueueTable;
use Bitrix\Crm\Integration\AI\Operation\FillItemFieldsFromCallTranscription;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Integration\AI\Operation\ScoreCallV2;
use Bitrix\Crm\Integration\AI\Result;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\StorageManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Settings\CopilotSettings;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\Timeline\AiReportDrawer\Support\ClientDataProvider;
use Bitrix\Crm\Service\Timeline\Config;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\NotSupportedException;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\UserField\Dispatcher;
use Bitrix\Main\Web\Json;
use CCrmActivityDirection;
use CCrmOwnerType;
use CUserOptions;

class AI extends Activity
{
	use CopilotResponseLoader;

	private const OPTION_NAME_NUMBER_OF_MANUAL_STARTS = 'timeline-copilot-button-in-call-manual-starts-v2';

	protected JobRepository $jobRepository;
	private UserPermissions $permissions;
	private Dispatcher $dispatcher;

	protected function init(): void
	{
		parent::init();

		$this->permissions = Container::getInstance()->getUserPermissions();
		$this->jobRepository = JobRepository::getInstance();
		$this->dispatcher = Dispatcher::instance();
	}

	protected function getDefaultPreFilters(): array
	{
		$filters = parent::getDefaultPreFilters();

		$filters[] = new ActionFilter\Scope(ActionFilter\Scope::NOT_REST);
		$filters[] = new class extends ActionFilter\Base {
			public function onBeforeAction(Event $event): ?EventResult
			{
				if ($event->getParameter('action')?->getName() === 'launchCopilot')
				{
					return null;
				}
				if (!AIManager::isAiCallProcessingEnabled())
				{
					$this->addError(ErrorCode::getAccessDeniedError());

					return new EventResult(EventResult::ERROR, null, 'crm', $this);
				}

				return null;
			}
		};

		return $filters;
	}

	/**
	 * @override
	 *
	 * @return array[]
	 */
	public function configureActions(): array
	{
		return [
			'mergeFields' => [
				'prefilters' => [
					new ActionFilter\HttpMethod(
						[
							ActionFilter\HttpMethod::METHOD_GET
						]
					),
					new ActionFilter\Csrf()
				]
			]
		];
	}

	// region AI and related sliders scenarios

	/**
	 * 'crm.timeline.ai.launchCopilot' method handler.
	 *
	 * @param int $activityId
	 * @param int $ownerTypeId
	 * @param int $ownerId
	 * @param string|null $scenario
	 *
	 * @return int[]|null
	 *
	 * @noinspection PhpUnused
	 */
	public function launchCopilotAction(
		int $activityId,
		int $ownerTypeId,
		int $ownerId,
		?string $scenario = null,
		?string $analyticsSource = null,
	): ?array
	{
		$scenario = empty($scenario) ? Scenario::FULL_SCENARIO : $scenario;
		$locator = ServiceLocator::getInstance();
		$container = Container::getInstance();
		$userId = $container->getContext()->getUserId();
		if (!$container->getUserPermissions($userId)->activity()->canRead($activityId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$activity = $container->getActivityBroker()->getById($activityId);
		if (!is_array($activity))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$context = new StepContext(
			activityId: $activityId,
			userId: $userId,
			scenarioName: $scenario,
			isManualLaunch: true,
			manualTarget: ItemIdentifier::createByParams($ownerTypeId, $ownerId),
			extra: [
				'sourceOwnerTypeId' => (int)$activity['OWNER_TYPE_ID'],
				'sourceOwnerId' => (int)$activity['OWNER_ID'],
			],
		);
		$canRead = $this->checkManualLaunchAccess(
			static fn(): bool => $locator->get(AccessGuard::class)->canRead($context),
			$activityId,
			$scenario,
		);
		if ($canRead === null)
		{
			return null;
		}
		if (!$canRead)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$activity = $this->loadActivity($activityId, $ownerTypeId, $ownerId);
		if ($activity === null)
		{
			return null;
		}

		if ($this->isContentClosedToTheReader($activity, $ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$provider = $activity['PROVIDER_ID'] ?? null;
		$anchorId = $activityId;
		if ($provider === Email::getId() && (int)($activity['THREAD_ID'] ?? 0) > 0)
		{
			$root = CopilotThreadCollector::findEntityLocalRoot((int)$activity['THREAD_ID'], $ownerTypeId, $ownerId);
			$anchorId = $root === null ? $activityId : (int)$root['ID'];
		}
		$scriptId = null;
		$context = (new StepContext(
			$anchorId, $context->getUserId(), $scenario, true, $provider, $context->getManualTarget(),
		))
			->withExtra('originalActivityId', $activityId)
			->withExtra('sourceOwnerTypeId', (int)$activity['OWNER_TYPE_ID'])
			->withExtra('sourceOwnerId', (int)$activity['OWNER_ID'])
			->withExtra('targetOwnerTypeId', $ownerTypeId)
			->withExtra('targetOwnerId', $ownerId)
			->withExtra('assessmentSettingsId', $scriptId)
			->withExtra('triggerDirection', (int)($activity['DIRECTION'] ?? 0))
			->withExtra('fillFieldsEntityAllowed', CopilotSettings::getCurrent()->isFillFieldsEnabledFor($ownerTypeId))
		;
		if (
			$provider === \Bitrix\Crm\Activity\Provider\Call::getId()
			&& $analyticsSource === Dictionary::ELEMENT_DROP_MENU
		)
		{
			$context = $context->withExtra('analyticsSource', $analyticsSource);
		}
		AIManager::resetGlobalSettingsCache();
		$admission = $this->checkManualLaunchAccess(
			static fn() => $locator->get(Admission::class)
				->admit($context, AccessGuard::ENTRY_TIMELINE, $scriptId, 'launch'),
			$activityId,
			$scenario,
		);
		if ($admission === null)
		{
			return null;
		}
		if (!$admission->isSuccess())
		{
			$this->addManualLaunchErrors($admission->getErrors(), $scenario);

			return null;
		}
		if (!in_array($ownerTypeId, AIManager::SUPPORTED_ENTITY_TYPE_IDS, true)
			&& !(in_array($scenario, [Scenario::FILL_FIELDS_SCENARIO, Scenario::TRANSCRIBE_RECORD_SCENARIO], true)
				&& AIManager::isEntityTypeSupported($ownerTypeId)))
		{
			$this->addErrors(Availability::result($scenario, [Availability::UNSUPPORTED])->getErrors());

			return null;
		}
		if (!$this->isUpdateEnable($ownerTypeId, $ownerId))
		{
			return null;
		}
		if (Scenario::isCallScoringScenario($scenario))
		{
			$checker = CallAssessmentItemChecker::getInstance()->setItem(ItemFactory::getByActivityId($activityId))->run();
			if (!$checker->isSuccess())
			{
				$this->addErrors($checker->getErrors());

				return null;
			}
		}

		$admissionData = $admission->getData();
		if (isset($admissionData['snapshot']))
		{
			$context = $context->withLaunchSnapshot($admissionData['snapshot'], 1);
		}
		else
		{
			$context = $context->withScenarioName($admissionData['plan']->effectiveScenario);
			if ($context->getScenarioName() === Scenario::CALL_SCORING_V2_SCENARIO)
			{
				$context = $context->withExtra('manualCallAssessment', true);
			}
		}
		$result = $locator->get(PipelineExecutor::class)->startOrResume($context);
		if (!$result?->isSuccess())
		{
			$this->addManualLaunchErrors(
				$result?->getErrors() ?: [AIErrorCode::getAIEngineNotFoundError()], $scenario,
			);

			return null;
		}

		return ['numberOfManualStarts' => $this->processNumberOfManualStarts()];
	}

	/**
	 * A failure of the access check reaches the user as a launch error, not as an internal server error.
	 *
	 * @return mixed the result of the check, or null when it failed
	 */
	private function checkManualLaunchAccess(\Closure $check, int $activityId, string $scenario): mixed
	{
		try
		{
			return $check();
		}
		catch (\Throwable $exception)
		{
			AIManager::logger()->error(
				'{date}: {class}: Manual launch access check failed for activity {activityId}, scenario {scenario}: '
				. '{exception}' . PHP_EOL,
				[
					'class' => self::class,
					'activityId' => $activityId,
					'scenario' => $scenario,
					'exception' => $exception,
				],
			);
			$this->addError(AIErrorCode::getJobExecutionFailedError());

			return null;
		}
	}

	/**
	 * A letter or a call closed to the reader (the letter itself or the root of its thread in the record) is no
	 * activity for him: its record, its transcript, its summary and the analysis of it retell what was said.
	 */
	private function isContentClosedToTheReader(array $activity, int $ownerTypeId, int $ownerId): bool
	{
		if (FormActivityConcealment::isCall($activity))
		{
			return $this->isContentClosedToReader($activity);
		}

		$concealment = FormActivityConcealment::forHitReader(Container::getInstance()->getContext()->getUserId());
		if (($activity['PROVIDER_ID'] ?? null) !== Email::getId() || !$concealment->mayClose())
		{
			return false;
		}

		$activityIds = [(int)($activity['ID'] ?? 0)];
		$threadId = (int)($activity['THREAD_ID'] ?? 0);
		$rootRow = $threadId > 0
			? CopilotThreadCollector::findEntityLocalRoot($threadId, $ownerTypeId, $ownerId)
			: null
		;
		if ($rootRow !== null)
		{
			$activityIds[] = (int)$rootRow['ID'];
		}

		return $concealment->closedLetterIdsOf($activityIds) !== [];
	}

	/**
	 * 'crm.timeline.ai.getCopilotTranscript' method handler.
	 *
	 * @param int $activityId
	 * @param int $ownerTypeId
	 * @param int $ownerId
	 *
	 * @return array|null
	 */
	public function getCopilotTranscriptAction(int $activityId, int $ownerTypeId, int $ownerId): ?array
	{
		$activity = $this->loadActivity($activityId, $ownerTypeId, $ownerId);
		if (!$activity)
		{
			return null;
		}

		if ($this->isContentClosedToTheReader($activity, $ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$transcription = $this->loadTranscript($activityId);
		if (!$transcription)
		{
			return null;
		}

		$callRecord = $this->getCallRecord($activityId, $ownerTypeId, $ownerId);
		if (!$callRecord)
		{
			return null;
		}

		$this->removeEntityBadgeByOwner(new ItemIdentifier($ownerTypeId, $ownerId));

		return [
			'aiJobResult' => $transcription,
			'callRecord' => $callRecord,
		];
	}

	/**
	 * 'crm.timeline.ai.getCopilotSummary' method handler.
	 *
	 * @param int $activityId
	 * @param int $ownerTypeId
	 * @param int $ownerId
	 * @param int|null $jobId
	 *
	 * @return array|null
	 */
	public function getCopilotSummaryAction(int $activityId, int $ownerTypeId, int $ownerId, ?int $jobId = null): ?array
	{
		$activity = $this->loadActivity($activityId, $ownerTypeId, $ownerId);
		if (!$activity)
		{
			return null;
		}

		if ($this->isContentClosedToTheReader($activity, $ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$resolvedActivityId = $activityId;
		$isEmail = $activity['PROVIDER_ID'] === Email::getId();
		if ($isEmail)
		{
			$threadId = (int)($activity['THREAD_ID'] ?? 0);
			if ($threadId > 0)
			{
				$rootRow = CopilotThreadCollector::findEntityLocalRoot($threadId, $ownerTypeId, $ownerId);
				if ($rootRow !== null)
				{
					$resolvedActivityId = (int)$rootRow['ID'];
				}
			}
		}

		$summary = $isEmail
			? $this->loadSummary($resolvedActivityId, $jobId, $ownerTypeId, $ownerId)
			: $this->loadSummary($resolvedActivityId, $jobId)
		;
		if (!$summary)
		{
			return null;
		}

		if ($isEmail && isset($summary['summary']))
		{
			$summary['summary'] = HtmlFilter::encode($summary['summary']);
		}

		if ($activity['PROVIDER_ID'] === OpenLine::getId())
		{
			// The chat of a client closed to the reader in a record the activity is bound to: its title carries
			// the name of the client, its dialog is the value of his communication. The record he opened stays.
			$communication = ClientDataProvider::communicationOf(
				$activityId,
				(int)$this->getCurrentUser()?->getId(),
				[['ENTITY_TYPE_ID' => $ownerTypeId, 'ENTITY_ID' => $ownerId]],
			);
			$isClientHidden = ($communication['IS_HIDDEN'] ?? false) === true;
			$userCode = $activity['PROVIDER_PARAMS']['USER_CODE'] ?? '';

			$result = [
				'aiJobResult' => $summary,
				'openline' => [
					'name' => $isClientHidden ? OpenLine::getName() : OpenLine::getChatName($userCode),
					'dialogId' => $isClientHidden ? null : ($communication['VALUE'] ?? null),
				],
			];
		}
		elseif ($activity['PROVIDER_ID'] === Email::getId())
		{
			$senderName = '';
			$rootActivity = $resolvedActivityId === $activityId
				? $activity
				: Container::getInstance()->getActivityBroker()->getById($resolvedActivityId);
			if ($rootActivity)
			{
				$from = $rootActivity['SETTINGS']['EMAIL_META']['from'] ?? null;
				if ($from)
				{
					$senderName = (new \Bitrix\Main\Mail\Address($from))->getName();
				}
			}

			$result = [
				'aiJobResult' => $summary,
				'emailThread' => [
					'activityId' => $resolvedActivityId,
					'subject' => Message::getSubjectById($resolvedActivityId),
					'senderName' => $senderName,
				],
			];
		}
		else
		{
			$callRecord = $this->getCallRecord($activityId, $ownerTypeId, $ownerId);
			if (!$callRecord)
			{
				return null;
			}

			$result = [
				'aiJobResult' => $summary,
				'callRecord' => $callRecord,
			];
		}

		$this->removeEntityBadgeByOwner(new ItemIdentifier($ownerTypeId, $ownerId));

		return $result;
	}

	/**
	 * 'crm.timeline.ai.getCopilotCallQuality' method handler.
	 *
	 * @param int $activityId
	 * @param int $ownerTypeId
	 * @param int $ownerId
	 * @param int|null $jobId
	 * @param int|null $assessmentSettingsId
	 *
	 * @return array|null
	 */
	public function getCopilotCallQualityAction(int $activityId, int $ownerTypeId, int $ownerId, ?int $jobId = null, ?int $assessmentSettingsId = null): ?array
	{
		$activity = $this->loadActivity($activityId, $ownerTypeId, $ownerId);
		if (!$activity)
		{
			return null;
		}

		if ($this->isContentClosedToTheReader($activity, $ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId)
		{
			$pullManager = new PullManager();
			$pullManager->subscribe($userId, $activityId);
		}

		$data = [
			'callRecord' => [],
			'callDirection' => $activity['DIRECTION'] ?? CCrmActivityDirection::Undefined,
		];

		$callRecord = $this->getCallRecord($activityId, $ownerTypeId, $ownerId);
		if ($callRecord === null)
		{
			$data['viewMode'] = ViewModeEnum::error->value;

			return $data;
		}

		$data['callRecord'] = $callRecord;

		$callQuality = $this->getCopilotCallQualityData($activityId, $jobId);
		if ($callQuality === null)
		{
			if ($assessmentSettingsId)
			{
				$callQualityAssessmentController = new CallQualityAssessment();
				$callQuality = $callQualityAssessmentController->getAction(
					$activityId,
					$assessmentSettingsId,
					$ownerTypeId,
					$ownerId,
				);

				return array_merge($data, $callQuality);
			}

			$data['viewMode'] = ViewModeEnum::emptyScriptList->value;

			return $data;
		}

		$data['callQuality'] = $callQuality;

		$this->prepareDataWithCallScoring($data, $activityId, $jobId);

		return $data;
	}

	/**
	 * 'crm.timeline.ai.fieldsFillingStatus' method handler.
	 *
	 * @param int $mergeId
	 *
	 * @return array
	 */
	public function fieldsFillingStatusAction(int $mergeId): array
	{
		$operation = $this->jobRepository->getFieldsFillingOperationById($mergeId);
		if ($operation)
		{
			$this->removeEntityBadgeByOwner(new ItemIdentifier($operation->getEntityTypeId(), $operation->getEntityId()));
		}

		return [
			'operationStatus' => $operation?->getOperationStatus(),
		];
	}

	/**
	 * 'crm.timeline.ai.mergeFields' method handler.
	 *
	 * @param int $mergeUuid
	 *
	 * @return array|null
	 *
	 * @throws ArgumentException
	 * @throws NotSupportedException
	 *
	 * @noinspection PhpUnused
	 */
	public function mergeFieldsAction(int $mergeUuid): ?array
	{
		$result = $this->getAndCheckFillFieldsResult($mergeUuid);
		if (!$result)
		{
			return null;
		}

		$factory = Container::getInstance()->getFactory($result->getTarget()?->getEntityTypeId());
		if (!$factory || !CCrmOwnerType::isUseFactoryBasedApproach($factory->getEntityTypeId()))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($result->getTarget()?->getEntityTypeId()));

			return null;
		}

		$item = $factory->getItem($result->getTarget()?->getEntityId());
		if (!$item)
		{
			$this->addError(ErrorCode::getOwnerNotFoundError());

			return null;
		}

		if (!$this->permissions->item()->canUpdateItem($item))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		if ($result->isInFinalOperationStatus())
		{
			$this->addError(AIErrorCode::getOperationIsCompleteError());

			return null;
		}

		// actualize conflicts info
		FillItemFieldsFromCallTranscription::calculateConflicts(
			$result->getPayload(),
			$factory,
			$item,
		);

		$feedbackResult = $this->jobRepository->getFillItemFieldsFromCallTranscriptionResultById($mergeUuid);

		return [
			'fields' => $this->prepareMergeFields($result->getPayload(), $factory, $item),
			'target' =>
				[
					'entityTypeName' => $factory->getEntityName(),
					'editorId' => $this->makeEditorId(
						$result->getTarget()?->getEntityTypeId(),
						$item->isCategoriesSupported() ? $item->getCategoryId() : null,
					),
					'feedbackWasSent' => Feedback::wasSent($feedbackResult),
				]
				+ $result->getTarget()?->jsonSerialize()
			,
			'editMode' => true,
		];
	}

	/**
	 * 'crm.timeline.ai.rejectMerge' method handler.
	 *
	 * @param int $mergeUuid
	 *
	 * @throws ArgumentOutOfRangeException
	 *
	 * @noinspection PhpUnused
	 */
	public function rejectMergeAction(int $mergeUuid): void
	{
		$result = $this->getAndCheckFillFieldsResult($mergeUuid);
		if (!$result)
		{
			return;
		}

		if ($result->isInFinalOperationStatus())
		{
			$this->addError(AIErrorCode::getOperationIsCompleteError());

			return;
		}

		$result->setOperationStatus(Result::OPERATION_STATUS_REJECTED);

		$updateResult = $this->jobRepository->updateFillItemFieldsFromCallTranscriptionResult($result);

		if ($updateResult->isSuccess())
		{
			FillItemFieldsFromCallTranscription::onAfterConflictReject($result);
		}
		else
		{
			$this->addErrors($updateResult->getErrors());
		}
	}

	/**
	 * 'crm.timeline.ai.applyMerge' method handler.
	 *
	 * @param int $mergeUuid
	 * @param array $fieldNamesToApply
	 *
	 * @throws ArgumentException
	 *
	 * @noinspection PhpUnused
	 */
	public function applyMergeAction(int $mergeUuid, array $fieldNamesToApply): void
	{
		$result = $this->getAndCheckFillFieldsResult($mergeUuid);
		if (!$result)
		{
			return;
		}

		if ($result->isInFinalOperationStatus())
		{
			$this->addError(AIErrorCode::getOperationIsCompleteError());

			return;
		}

		$factory = Container::getInstance()->getFactory($result->getTarget()?->getEntityTypeId());
		if (!$factory || !CCrmOwnerType::isUseFactoryBasedApproach($factory->getEntityTypeId()))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($result->getTarget()?->getEntityTypeId()));

			return;
		}

		$item = $factory->getItem($result->getTarget()?->getEntityId());
		if (!$item)
		{
			$this->addError(ErrorCode::getOwnerNotFoundError());

			return;
		}

		if (!$this->permissions->item()->canUpdateItem($item))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return;
		}

		//todo move to operation?
		$categoryId = $item->isCategoriesSupported() ? $item->getCategoryId() : null;
		$whitelist = (new FieldDataProvider($factory->getEntityTypeId(), Context::SCOPE_AI))
			->getDisplayedInEntityEditorFieldData($this->getCurrentUser()?->getId(), $categoryId)
		;

		$payload = $result->getPayload();
		foreach ($payload?->singleFields as $singleField)
		{
			if (
				isset($whitelist[$singleField->name])
				&& in_array($singleField->name, $fieldNamesToApply, true)
				&& !$singleField->isApplied
				&& $item->hasField($singleField->name)
			)
			{
				$item->set($singleField->name, $singleField->aiValue);
				$singleField->isApplied = true;
			}
		}

		$multipleValueMerger = new MultipleValueMerger();
		foreach ($payload?->multipleFields as $multipleField)
		{
			if (
				isset($whitelist[$multipleField->name])
				&& in_array($multipleField->name, $fieldNamesToApply, true)
				&& !$multipleField->isApplied
				&& $item->hasField($multipleField->name)
			)
			{
				$field = $factory->getFieldsCollection()->getField($multipleField->name);
				if ($field === null)
				{
					continue;
				}

				$previousValue = $item->get($multipleField->name);
				$previousValues = $multipleValueMerger->merge(
					$field,
					$previousValue,
					[],
				);
				$newValue = $multipleValueMerger->merge(
					$field,
					$previousValue,
					$multipleField->aiValues,
				);
				if (count($newValue) > count($previousValues))
				{
					$item->set($multipleField->name, $newValue);
				}

				$multipleField->isApplied = true;
			}
		}

		$context = (new Context())
			->setUserId($this->getCurrentUser()?->getId())
			->setScope(Context::SCOPE_AI)
		;

		$operation = $factory->getUpdateOperation($item, $context)
			// disable all checks except check access
			->disableAllChecks()
			->enableCheckAccess()
			->disableBizProc()
			->disableAutomation()
		;

		$updateResult = $operation->launch();
		if (!$updateResult->isSuccess())
		{
			$this->addErrors($updateResult->getErrors());

			return;
		}

		$result->setOperationStatus(Result::OPERATION_STATUS_APPLIED);

		$saveResult = $this->jobRepository->updateFillItemFieldsFromCallTranscriptionResult($result);
		if ($saveResult->isSuccess())
		{
			FillItemFieldsFromCallTranscription::onAfterConflictApply($result);
		}
		else
		{
			$this->addErrors($saveResult->getErrors());
		}
	}
	// endregion

	// region Send feedback scenarios
	/** @noinspection PhpUnused */
	public function sendFeedbackAction(int $mergeUuid): void
	{
		$result = $this->getAndCheckFillFieldsResult($mergeUuid);
		if (!$result)
		{
			return;
		}

		$consentResult = Feedback::grantConsent($result);
		if (!$consentResult->isSuccess())
		{
			$this->addErrors($consentResult->getErrors());

			return;
		}

		$enqueueResult = Feedback::addToSendQueue($result);
		if (!$enqueueResult->isSuccess())
		{
			$this->addErrors($enqueueResult->getErrors());
		}
	}

	/** @noinspection PhpUnused */
	public function wasFeedbackSentAction(int $mergeUuid): ?bool
	{
		$result = $this->getAndCheckFillFieldsResult($mergeUuid);
		if (!$result)
		{
			return null;
		}

		return Feedback::wasSent($result);
	}
	// endregion

	/**
	 * @param int $mergeUuid
	 *
	 * @return Result<FillItemFieldsFromCallTranscriptionPayload>|null
	 */
	private function getAndCheckFillFieldsResult(int $mergeUuid): ?Result
	{
		$result = $this->jobRepository->getFillItemFieldsFromCallTranscriptionResultById($mergeUuid);
		if (!$result || $this->isOperationOfClosedCall($result))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		if ($result->isPending() || !$result->isSuccess())
		{
			$this->addError(new Error('Only successful finished jobs are allowed', AIErrorCode::JOB_IN_WRONG_STATUS));

			return null;
		}

		if (
			!$result->getTarget()
			|| !$this->permissions->item()->canUpdateItemIdentifier($result->getTarget())
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		return $result;
	}

	/**
	 * Whether the fields an operation filled were taken from a call closed to the user of the hit: the operation is
	 * the child of the summary of the call ({@see JobRepository::getFillItemFieldsFromCallTranscriptionResult()}),
	 * and the values it offers retell the talk. Nothing is read for a user nothing may be closed to.
	 */
	private function isOperationOfClosedCall(Result $result): bool
	{
		$concealment = FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId());
		$parentJobId = (int)$result->getParentJobId();
		if ($parentJobId <= 0 || !$concealment->mayClose())
		{
			return false;
		}

		$parent = QueueTable::query()
			->setSelect(['ENTITY_TYPE_ID', 'ENTITY_ID'])
			->where('ID', $parentJobId)
			->fetch()
		;
		if (!is_array($parent) || (int)$parent['ENTITY_TYPE_ID'] !== CCrmOwnerType::Activity)
		{
			return false;
		}

		$activityId = (int)$parent['ENTITY_ID'];

		return isset($concealment->closedContentIdsOf([$activityId])[$activityId]);
	}

	private function processNumberOfManualStarts(): int
	{
		$numberOfManualStarts = (int)CUserOptions::getOption(
			'crm',
			self::OPTION_NAME_NUMBER_OF_MANUAL_STARTS,
			0
		);

		$newNumberOfManualStarts = $numberOfManualStarts + 1;

		CUserOptions::setOption(
			'crm',
			self::OPTION_NAME_NUMBER_OF_MANUAL_STARTS,
			$newNumberOfManualStarts
		);

		return $newNumberOfManualStarts;
	}

	protected function removeEntityBadgeByOwner(ItemIdentifier $identifier): void
	{
		$currentUserId = (int)$this->getCurrentUser()?->getId();
		$assignedById = Container::getInstance()
			->getFactory($identifier->getEntityTypeId())
			?->getItem($identifier->getEntityId())?->getAssignedById()
		;
		if ($currentUserId === $assignedById)
		{
			Badge::deleteByEntity($identifier, Badge::AI_FIELDS_FILLING_RESULT);
		}
	}

	private function makeEditorId(int $entityTypeId, ?int $categoryId = null): string
	{
		// Universal card-editor config id for any Factory-based entity, including smart processes.
		// For Deal/Lead this yields the same ids as before ('deal_details'/'lead_details',
		// with the '_c_{categoryId}' suffix for categorized deals) — full parity.
		return (new EntityEditorOptionBuilder($entityTypeId))
			->setCategoryId($categoryId)
			->build()
		;
	}

	private function getCallRecord(int $activityId, int $ownerTypeId, int $ownerId): ?array
	{
		$activity = $this->loadActivity($activityId, $ownerTypeId, $ownerId);
		if (!$activity)
		{
			return null;
		}

		$elementIds = unserialize((string)($activity['STORAGE_ELEMENT_IDS'] ?? ''), ['allowed_classes' => false]);
		if (
			!is_array($elementIds)
			|| empty($elementIds)
			|| !isset($elementIds[0])
			|| (int)$elementIds[0] <= 0
		)
		{
			$this->addError(new Error('Call record not found'));

			return null;
		}

		$storageTypeId = $activity['STORAGE_TYPE_ID'];
		try
		{
			// pick first call
			$fileInfo = StorageManager::getFileInfo(
				(int)$elementIds[0],
				$storageTypeId,
				true,
				[
					'OWNER_ID' => (int)$activity['ID'],
					'OWNER_TYPE_ID' => CCrmOwnerType::Activity,
				]
			);
		}
		catch (NotSupportedException $exception)
		{
			$this->addError(new Error($exception->getMessage()));

			return null;
		}

		if (
			!is_array($fileInfo)
			|| empty($fileInfo)
			|| !in_array(GetFileExtension(mb_strtolower($fileInfo['NAME'])), Config::ALLOWED_AUDIO_EXTENSIONS, true)
		)
		{
			$this->addError(new Error('Call record not found'));

			return null;
		}

		return [
			'src' => $fileInfo['VIEW_URL'],
			'id' => mb_substr($activity['ORIGIN_ID'], 3),
			'title' => CCrmOwnerType::GetCaption($ownerTypeId, $ownerId),
		];
	}

	private function getCopilotCallQualityData(int $activityId, ?int $jobId): ?array
	{
		$aiQualityAssessmentController = AiQualityAssessmentController::getInstance();
		$callQuality = $aiQualityAssessmentController->getByActivityIdAndJobId($activityId, $jobId);
		if ($callQuality === null)
		{
			return null;
		}

		$callQuality['PREV_ASSESSMENT_AVG'] = $aiQualityAssessmentController
			->getPrevAvgAssessmentValue($callQuality['RATED_USER_ID'] ?? 0)
		;
		$callQuality['USE_IN_RATING'] = ($callQuality['USE_IN_RATING'] ?? 'N') === 'Y';
		$callQuality['IS_PROMPT_CHANGED'] = PromptsChecker::isChanged(
			$callQuality['PROMPT'],
			$callQuality['ACTUAL_PROMPT'],
		);

		$callQuality['RECOMMENDATIONS'] = '';
		$callQuality['SUMMARY'] = '';

		return $callQuality;
	}

	private function prepareDataWithCallScoring(array &$data, int $activityId, ?int $jobId): void
	{
		$callScoringResult = $this->jobRepository->getCallScoringResult($activityId, $jobId);

		if ($callScoringResult === null || !$callScoringResult->isSuccess())
		{
			$data['viewMode'] = ViewModeEnum::error->value;

			return;
		}

		if ($callScoringResult->isPending())
		{
			$data['viewMode'] = ViewModeEnum::pending->value;

			return;
		}

		/** @var ScoreCallV2Payload $payload */
		$payload = $callScoringResult->getPayload();
		$data['callQuality']['RECOMMENDATIONS'] = $payload?->recommendations;

		if (AIManager::isCallScoringV2Enabled())
		{
			$data['callQuality']['SUMMARY'] = empty($payload?->criteriaScores) ? null : $payload->criteriaScores;
		}
		else
		{
			$data['callQuality']['SUMMARY'] = !empty($payload?->criteriaScores)
				? Json::encode($payload->criteriaScores)
				: null
			;
		}

		if (empty($data['callQuality']['RECOMMENDATIONS']))
		{
			$data['viewMode'] = ViewModeEnum::error->value;
		}
		else
		{
			$data['viewMode'] = ViewModeEnum::usedCurrentVersionOfScript->value;
		}
	}

	private function prepareMergeFields(
		FillItemFieldsFromCallTranscriptionPayload $payload,
		Factory $factory,
		\Bitrix\Crm\Item $item
	): array
	{
		$json = [];
		$multipleValueMerger = new MultipleValueMerger();

		//todo move to operation?
		$categoryId = $item->isCategoriesSupported() ? $item->getCategoryId() : null;
		$whitelist = (new FieldDataProvider($factory->getEntityTypeId(), Context::SCOPE_AI))
			->getDisplayedInEntityEditorFieldData($this->getCurrentUser()?->getId(), $categoryId)
		;

		foreach (array_merge($payload->singleFields, $payload->multipleFields) as $dtoField)
		{
			/** @var SingleFieldFillPayload|MultipleFieldFillPayload $dtoField */

			$field = $factory->getFieldsCollection()->getField($dtoField->name);
			if (
				!$field
				|| !$item->hasField($dtoField->name)
				|| !isset($whitelist[$dtoField->name]) // return only fields that are displayed in entity details
				|| $dtoField->isApplied // return only fields that were not automatically applied to item
			)
			{
				continue;
			}

			if ($dtoField instanceof SingleFieldFillPayload)
			{
				$newValue = $dtoField->aiValue;
			}
			elseif ($dtoField instanceof MultipleFieldFillPayload)
			{
				$currentValue = $item->get($dtoField->name);
				$currentValues = $multipleValueMerger->merge($field, $currentValue, []);
				$newValue = $multipleValueMerger->merge(
					$field,
					$currentValue,
					$dtoField->aiValues,
				);
				if (count($newValue) === count($currentValues))
				{
					continue;
				}
			}
			else
			{
				throw new NotSupportedException('Unknown payload field type');
			}

			$json[] = [
				'name' => $field->getName(),
				'title' => $field->getTitle(),
				'isMultiple' => $field->isMultiple(),
				'type' => $field->getType(),
				'isUserField' => $field->isUserField(),
				'aiModel' => [
					'IS_EMPTY' => $field->isValueEmpty($newValue),
					'SIGNATURE' => $this->dispatcher->getSignature([
						'ENTITY_ID' => $factory->getUserFieldEntityId(),
						'FIELD' => $field->getName(),
						'VALUE' => $newValue,
					]),
					'VALUE' => $newValue,
				],
			];
		}

		return $json;
	}

	private function addManualLaunchErrors(array $errors, string $scenario): void
	{
		foreach ($errors as $error)
		{
			if ($error->getCode() === Availability::READ_DENIED)
			{
				$this->addError(ErrorCode::getAccessDeniedError());
			}
			elseif (in_array($error->getCode(), [Availability::RESULT_CHANGED, Availability::UNSUPPORTED], true))
			{
				$customData = $error->getCustomData();
				$hasWebContext =
					is_array($customData)
					&& ($customData['version'] ?? null) === 1
					&& ($customData['scenario'] ?? null) === $scenario
					&& is_array($customData['reasons'] ?? null)
					&& array_is_list($customData['reasons'])
					&& is_array($customData['missingPermissions'] ?? null)
					&& array_is_list($customData['missingPermissions'])
				;
				$reasonCodes = [];
				if ($hasWebContext)
				{
					foreach ($customData['reasons'] as $reason)
					{
						if (
							!is_array($reason)
							|| !is_string($reason['message'] ?? null)
							|| !in_array($reason['code'] ?? null, [
								Availability::PERMISSIONS_REQUIRED,
								Availability::DISABLED,
								Availability::SCENARIO_DISABLED,
								Availability::READ_DENIED,
								Availability::EDIT_DENIED,
								Availability::UNSUPPORTED,
								Availability::RESULT_CHANGED,
							], true)
							|| in_array($reason['code'], $reasonCodes, true)
						)
						{
							$hasWebContext = false;

							break;
						}
						$reasonCodes[] = $reason['code'];
					}
					$permissionOrder = \Bitrix\Crm\Copilot\ManualLaunch\PermissionMap::ORDER;
					$previousPosition = -1;
					foreach ($customData['missingPermissions'] as $permission)
					{
						$position = is_array($permission)
							? array_search($permission['id'] ?? null, $permissionOrder, true)
							: false
						;
						if (
							$position === false
							|| $position <= $previousPosition
							|| !is_string($permission['name'] ?? null)
						)
						{
							$hasWebContext = false;

							break;
						}
						$previousPosition = $position;
					}
				}
				if ($hasWebContext && in_array($error->getCode(), $reasonCodes, true))
				{
					$this->addError($error);
				}
				else
				{
					$this->addErrors(Availability::result($scenario, [$error->getCode()])->getErrors());
				}
			}
			else
			{
				$this->addError($error);
			}
		}
	}
}
