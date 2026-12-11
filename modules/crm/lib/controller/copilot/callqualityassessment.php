<?php

namespace Bitrix\Crm\Controller\Copilot;

use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Controller\Timeline\AI;
use Bitrix\Crm\Controller\Timeline\trait\ActivityLoader;
use Bitrix\Crm\Controller\Timeline\trait\ActivityPermissionsChecker;
use Bitrix\Crm\Copilot\AiQualityAssessment\Controller\AiQualityAssessmentController;
use Bitrix\Crm\Copilot\AiQualityAssessment\Entity\AiQualityAssessmentTable;
use Bitrix\Crm\Copilot\AiQualityAssessment\ViewModeEnum;
use Bitrix\Crm\Copilot\CallAssessment\CallAssessmentItem;
use Bitrix\Crm\Copilot\CallAssessment\CallAssessmentItemChecker;
use Bitrix\Crm\Copilot\CallAssessment\Controller\CopilotCallAssessmentController;
use Bitrix\Crm\Copilot\ManualLaunch\AccessGuard;
use Bitrix\Crm\Copilot\ManualLaunch\Admission;
use Bitrix\Crm\Copilot\ManualLaunch\Availability;
use Bitrix\Crm\Copilot\Pipeline\PipelineExecutor;
use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Operation\OperationState;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Integration\AI\Operation\ScoreCall;
use Bitrix\Crm\Integration\AI\Result;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MultiValueStoreService;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Scope;

final class CallQualityAssessment extends Base
{
	use ActivityLoader;
	use ActivityPermissionsChecker;

	protected function getDefaultPreFilters(): array
	{
		$filters = parent::getDefaultPreFilters();
		$filters[] = new Scope(Scope::NOT_REST);

		return $filters;
	}

	// region Actions

	/**
	 * 'crm.copilot.callqualityassessment.get' method handler.
	 *
	 * @param int $activityId
	 * @param int $assessmentSettingsId
	 * @param int $ownerTypeId
	 * @param int $ownerId
	 *
	 * @return array|null
	 */
	public function getAction(
		int $activityId,
		int $assessmentSettingsId,
		int $ownerTypeId,
		int $ownerId,
	): ?array
	{
		$activity = $this->loadActivity(
			$activityId,
			$ownerTypeId,
			$ownerId,
		);
		if (!$activity)
		{
			return null;
		}

		// The scoring of a call closed to the user retells the talk.
		if ($this->isContentClosedToReader($activity))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$quality = AiQualityAssessmentController::getInstance()->getList([
			'filter' => [
				'ACTIVITY_ID' => $activityId,
				'ACTIVITY_TYPE' => AiQualityAssessmentTable::ACTIVITY_TYPE_CALL,
				'ASSESSMENT_SETTING_ID' => $assessmentSettingsId,
			],
			'limit' => 1,
		])->current();

		if ($quality)
		{
			return (new AI())->getCopilotCallQualityAction(
				$activityId,
				$ownerTypeId,
				$ownerId,
				$quality->getJobId(),
			);
		}

		$callAssessment = CopilotCallAssessmentController::getInstance()->getById($assessmentSettingsId);
		if ($callAssessment === null)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$itemIdentifier = new ItemIdentifier($ownerTypeId, $ownerId);
		$operationState = new OperationState($activityId, $itemIdentifier);
		$prevAssessmentAvg = AiQualityAssessmentController::getInstance()->getPrevAvgAssessmentValue($activity['RESPONSIBLE_ID']);

		return [
			'callQuality' => [
				'ID' => null,
				'CREATED_AT' => null,
				'ASSESSMENT_SETTING_ID' => $callAssessment->getId(),
				'ASSESSMENT_SETTINGS_STATUS' => $callAssessment->getStatus(),
				'ASSESSMENT' => null,
				'ASSESSMENT_AVG' => $prevAssessmentAvg,
				'PREV_ASSESSMENT_AVG' => $prevAssessmentAvg,
				'IS_PROMPT_CHANGED' => false,
				'USE_IN_RATING' => false,
				'PROMPT' => $callAssessment->getPrompt(),
				'ACTUAL_PROMPT' => $callAssessment->getPrompt(),
				'PROMPT_UPDATED_AT' => $callAssessment->getUpdatedAt(),
				'TITLE' => $callAssessment->getTitle(),
				'SUMMARY' => null,
				'RECOMMENDATIONS' => null,
			],
			'viewMode' => (
				$operationState->isCallScoringScenarioPending()
					? ViewModeEnum::pending->value
					: ViewModeEnum::usedNotAssessmentScript->value
			),
		];
	}

	/**
	 * 'crm.copilot.callqualityassessment.doAssessment' method handler.
	 *
	 * @param int $activityId
	 * @param int $assessmentSettingsId
	 * @param int $ownerTypeId
	 * @param int $ownerId
	 *
	 * @return Result|null
	 */
	public function doAssessmentAction(
		int $activityId,
		int $assessmentSettingsId,
		int $ownerTypeId,
		int $ownerId,
	): ?Result
	{
		$itemIdentifier = ItemIdentifier::createByParams($ownerTypeId, $ownerId);
		if ($itemIdentifier === null)
		{
			$this->addError(ErrorCode::getOwnerNotFoundError());

			return null;
		}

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
			scenarioName: Scenario::CALL_SCORING_SCENARIO,
			isManualLaunch: true,
			manualTarget: $itemIdentifier,
			extra: [
				'sourceOwnerTypeId' => (int)$activity['OWNER_TYPE_ID'],
				'sourceOwnerId' => (int)$activity['OWNER_ID'],
			],
		);
		if (!$locator->get(AccessGuard::class)->canRead($context))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$activity = $this->loadActivity(
			$activityId, $itemIdentifier->getEntityTypeId(), $itemIdentifier->getEntityId(),
		);
		if ($activity === null)
		{
			return null;
		}
		if ($this->isContentClosedToReader($activity))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}
		AIManager::resetGlobalSettingsCache();
		$scenario = Scenario::resolveCallScoringScenarioName();
		$context = $context
			->withScenarioName($scenario)
			->withActivityProvider($activity['PROVIDER_ID'] ?? null)
			->withExtra('originalActivityId', $activityId)
			->withExtra('sourceOwnerTypeId', (int)$activity['OWNER_TYPE_ID'])
			->withExtra('sourceOwnerId', (int)$activity['OWNER_ID'])
			->withExtra('targetOwnerTypeId', $itemIdentifier->getEntityTypeId())
			->withExtra('targetOwnerId', $itemIdentifier->getEntityId())
			->withExtra('triggerDirection', (int)($activity['DIRECTION'] ?? 0))
			->withExtra('assessmentSettingsId', $assessmentSettingsId)
		;
		$admission = $locator->get(Admission::class)->admit(
			$context, AccessGuard::ENTRY_ASSESSMENT, $assessmentSettingsId, 'reassess',
		);
		if (!$admission->isSuccess())
		{
			$this->addManualLaunchErrors($admission->getErrors(), $scenario);

			return null;
		}
		if (!in_array($itemIdentifier->getEntityTypeId(), AIManager::SUPPORTED_ENTITY_TYPE_IDS, true))
		{
			$this->addErrors(Availability::result($scenario, [Availability::UNSUPPORTED])->getErrors());

			return null;
		}
		if (!$this->isUpdateEnable($itemIdentifier->getEntityTypeId(), $itemIdentifier->getEntityId()))
		{
			return null;
		}
		$entity = CopilotCallAssessmentController::getInstance()->getById($assessmentSettingsId);
		if ($entity === null)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}
		$checker = CallAssessmentItemChecker::getInstance()->setItem(CallAssessmentItem::createFromEntity($entity))->run();
		if (!$checker->isSuccess())
		{
			$this->addErrors($checker->getErrors());

			return null;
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
		if ($result?->isSuccess() === false)
		{
			$this->addManualLaunchErrors($result->getErrors(), $scenario);
		}
		if (!AIManager::isCallScoringV2Enabled() && $result?->isSuccess() && $result->getJobId() !== null)
		{
			$key = ScoreCall::generateJobCallAssessmentBindKey($result->getJobId(), $activityId);
			MultiValueStoreService::getInstance()->set($key, $assessmentSettingsId);
		}

		return $result;
	}

	// endregion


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
