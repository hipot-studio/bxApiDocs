<?php

namespace Bitrix\Crm\Controller\Copilot;

use Bitrix\Crm\Feature\BitrixGptPermissions;
use Bitrix\Crm\Activity\Mail\CopilotThreadCollector;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Controller\Timeline\Trait\ActivityLoader;
use Bitrix\Crm\Copilot\ManualLaunch\AccessGuard;
use Bitrix\Crm\Copilot\ManualLaunch\Admission;
use Bitrix\Crm\Copilot\ManualLaunch\Availability;
use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Integration\BizProc\CallAssessmentAiAgent;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Scope;

final class ManualLaunchAvailability extends Base
{
	use ActivityLoader;

	private Admission $admission;

	protected function init(): void
	{
		parent::init();
		$this->admission = ServiceLocator::getInstance()->get(Admission::class);
	}

	protected function getDefaultPreFilters(): array
	{
		return [...parent::getDefaultPreFilters(), new Scope(Scope::NOT_REST)];
	}

	public function getAction(
		int $activityId,
		int $ownerTypeId,
		int $ownerId,
		?int $assessmentSettingsId = null,
		string $mode = 'launch',
	): ?array
	{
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
			scenarioName: Scenario::FULL_SCENARIO,
			isManualLaunch: true,
			manualTarget: ItemIdentifier::createByParams($ownerTypeId, $ownerId),
			extra: [
				'sourceOwnerTypeId' => (int)$activity['OWNER_TYPE_ID'],
				'sourceOwnerId' => (int)$activity['OWNER_ID'],
			],
		);
		if (!ServiceLocator::getInstance()->get(AccessGuard::class)->canRead($context))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$activity = $this->loadActivity($activityId, $ownerTypeId, $ownerId);
		if ($activity === null)
		{
			return null;
		}
		$anchorId = $activityId;
		$provider = $activity['PROVIDER_ID'] ?? null;
		if ($provider === Email::getId() && (int)($activity['THREAD_ID'] ?? 0) > 0)
		{
			$root = CopilotThreadCollector::findEntityLocalRoot((int)$activity['THREAD_ID'], $ownerTypeId, $ownerId);
			$anchorId = $root === null ? $activityId : (int)$root['ID'];
		}
		$context = (new StepContext(
			$anchorId, $context->getUserId(), Scenario::FULL_SCENARIO, true, $provider, $context->getManualTarget(),
		))
			->withExtra('originalActivityId', $activityId)
			->withExtra('sourceOwnerTypeId', (int)$activity['OWNER_TYPE_ID'])
			->withExtra('sourceOwnerId', (int)$activity['OWNER_ID'])
			->withExtra('targetOwnerTypeId', $ownerTypeId)
			->withExtra('targetOwnerId', $ownerId)
			->withExtra('triggerDirection', (int)($activity['DIRECTION'] ?? 0))
		;
		if (!ServiceLocator::getInstance()->get(AccessGuard::class)->canRead($context))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$response = ['version' => 1, 'scenarios' => []];
		foreach ([
			Scenario::FULL_SCENARIO,
			Scenario::TRANSCRIBE_RECORD_SCENARIO,
			Scenario::SUMMARIZE_SCENARIO,
			Scenario::FILL_FIELDS_SCENARIO,
			Scenario::CALL_SCORING_SCENARIO,
			Scenario::CALL_SCORING_V2_SCENARIO,
			Scenario::ANALYZE_COMMUNICATION_SCENARIO,
		] as $scenario)
		{
			AIManager::resetGlobalSettingsCache();
			$isAssessment = Scenario::isCallScoringScenario($scenario) && $assessmentSettingsId !== null;
			$scriptId = $isAssessment ? $assessmentSettingsId : null;
			$result = $this->admission->inspect(
				$context->withScenarioName($scenario),
				$isAssessment ? AccessGuard::ENTRY_ASSESSMENT : AccessGuard::ENTRY_TIMELINE,
				$scriptId,
				$mode,
			);
			if (array_filter($result->getErrors(),
				static fn(\Bitrix\Main\Error $error): bool => $error->getCode() === Availability::READ_DENIED) !== [])
			{
				$this->addError(ErrorCode::getAccessDeniedError());

				return null;
			}
			$data = $result->getData()['scenarios'][$scenario];
			$unsupported = !in_array($ownerTypeId, AIManager::SUPPORTED_ENTITY_TYPE_IDS, true)
				&& !(in_array($scenario, [Scenario::FILL_FIELDS_SCENARIO, Scenario::TRANSCRIBE_RECORD_SCENARIO], true)
					&& AIManager::isEntityTypeSupported($ownerTypeId))
			;
			if (Feature::isEnabled(BitrixGptPermissions::class)
				&& Scenario::isCallScoringScenario($scenario) && AIManager::isCallScoringV2Enabled())
			{
				$unsupported = !(new CallAssessmentAiAgent())->checkManualLaunchTransport()->isSuccess() || $unsupported;
			}
			if ($unsupported && !in_array(Availability::UNSUPPORTED, array_column($data['reasons'], 'code'), true))
			{
				$failure = Availability::result($scenario, [Availability::UNSUPPORTED]);
				$data['allowed'] = false;
				$data['reasons'] = array_merge($data['reasons'], $failure->getData()['scenarios'][$scenario]['reasons']);
			}
			$response['scenarios'][$scenario] = $data;
		}

		return $response;
	}
}
