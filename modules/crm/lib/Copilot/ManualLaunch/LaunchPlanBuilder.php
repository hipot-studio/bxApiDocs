<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Crm\Activity\Provider;
use Bitrix\Crm\Copilot\Pipeline\ScenarioRegistry;
use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Copilot\Pipeline\StepResultResolver;
use Bitrix\Crm\Copilot\Pipeline\TargetResolver;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\JobRepository;
use Bitrix\Crm\Integration\AI\Operation;
use Bitrix\Crm\Integration\AI\Operation\Autostart\FillFieldsSettings;
use Bitrix\Crm\Integration\AI\Operation\Autostart\ScenarioOverrideResolver;
use Bitrix\Crm\Integration\AI\Operation\Autostart\Slider\AutomationScenarioRegistry;
use Bitrix\Crm\Integration\AI\Result;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Settings\CopilotSettings;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Web\Json;

final class LaunchPlanBuilder
{
	private readonly ScenarioRegistry $registry;
	private readonly StepResultResolver $resolver;

	public function __construct(
		?ScenarioRegistry $registry = null,
		?StepResultResolver $resolver = null,
	)
	{
		$this->registry = $registry ?? ServiceLocator::getInstance()->get(ScenarioRegistry::class);
		$this->resolver = $resolver ?? new StepResultResolver();
	}

	public function build(StepContext $context, string $entryKind, ?int $scriptId, string $mode): LaunchPlan
	{
		JobRepository::getInstance()->cleanRuntimeCache();
		$context = $this->normalizeContext($context)->withExtra('assessmentSettingsId', $scriptId);
		$requested = $context->getScenarioName();
		$settings = $this->readSettings($context);
		$effective = $requested === Operation\Scenario::FULL_SCENARIO
			? Operation\Scenario::filterFullScenarioByGlobalSettings($requested)
			: $requested
		;
		if (Operation\Scenario::isCallScoringScenario($requested) && $settings['callScoringV2'])
		{
			$effective = Operation\Scenario::CALL_SCORING_V2_SCENARIO;
		}
		$scenario = $this->registry->getByName($effective);
		$settings['scenarioEnabled'] = $scenario?->isEnabled() ?? false;
		$supported = in_array($entryKind, [AccessGuard::ENTRY_TIMELINE, AccessGuard::ENTRY_ASSESSMENT], true)
			&& in_array($mode, ['launch', 'reassess'], true)
			&& ($scriptId === null || $scriptId > 0)
			&& ($requested === Operation\Scenario::FULL_SCENARIO || PermissionMap::forScenario($requested) !== null)
			&& $scenario !== null
			&& (
				$entryKind !== AccessGuard::ENTRY_ASSESSMENT
				|| PermissionMap::forScenario($requested) === 'ASSESS_CALL'
			)
			&& in_array($context->getActivityProvider(), [
				Provider\Call::getId(), Provider\Email::getId(), Provider\OpenLine::getId(),
			], true)
		;
		$steps = $scenario?->resolveSteps($context->getActivityProvider()) ?? [];
		$isCall = $context->getActivityProvider() === Provider\Call::getId();
		if (!$isCall && in_array(PermissionMap::forScenario($requested), ['TRANSCRIBE', 'ASSESS_CALL'], true))
		{
			$supported = false;
		}

		if ($requested === Operation\Scenario::FULL_SCENARIO)
		{
			$steps = array_values(array_filter($steps, static function(string $step) use ($settings, $scriptId): bool {
				$permission = PermissionMap::forOperation($step);
				if ($permission === 'FILL_FIELDS' && !$settings['fillFieldsEntityAllowed'])
				{
					return false;
				}
				if ($step === Operation\ScoreCallV2::class && $scriptId === null)
				{
					return false;
				}

				return $permission === 'TRANSCRIBE' || ($settings['permissions'][$permission] ?? false);
			}));
		}

		if ($isCall && $effective === Operation\Scenario::CALL_SCORING_V2_SCENARIO)
		{
			$steps = $this->v2Steps($context, $entryKind, $scriptId, $settings);
		}

		$required = [];
		$requestedPermission = PermissionMap::forScenario($requested);
		if ($requestedPermission !== null)
		{
			$required[] = $requestedPermission;
		}
		$reusable = [];
		$pending = [];
		$unfinishedSteps = [];
		foreach ($steps as $step)
		{
			$permission = PermissionMap::forOperation($step);
			if ($permission === null)
			{
				$supported = false;
				continue;
			}
			$existing = $this->resolver->resolve($step, $context);
			if ($existing?->isPending())
			{
				$pending[] = $step::TYPE_ID;
			}
			$isReusable = !$this->hasUnfinishedInput($step, $isCall, $unfinishedSteps)
				&& $existing !== null
				&& !$existing->isPending()
				&& $existing->isSuccess()
				&& ($existing->getJobId() ?? 0) > 0
				&& $existing->getTypeId() === $step::TYPE_ID
				&& !$step::shouldRelaunch($existing, $context)
				&& $step::canProceedToNextStep($existing, $context)
				&& !($mode === 'reassess' && $permission === 'ASSESS_CALL')
			;
			if ($isReusable)
			{
				$reusable[$step::TYPE_ID] = [
					'jobId' => $existing->getJobId(),
					'fingerprint' => self::fingerprint($existing),
				];
			}
			else
			{
				$required[] = $permission;
				$unfinishedSteps[$step] = true;
			}
		}

		return new LaunchPlan(
			$requested, $effective, $steps, PermissionMap::ordered($required), $reusable, $pending, $settings,
			$supported,
		);
	}

	private function hasUnfinishedInput(string $step, bool $isCall, array $unfinishedSteps): bool
	{
		if ($step === Operation\FillItemFieldsFromCallTranscription::class)
		{
			return isset($unfinishedSteps[Operation\SummarizeCallTranscription::class]);
		}
		if (!$isCall)
		{
			return false;
		}

		return match ($step)
		{
			Operation\SummarizeCallTranscription::class,
			Operation\ScoreCall::class,
			Operation\SelectCallScoreScript::class,
			Operation\AnalyzeCommunication::class
				=> isset($unfinishedSteps[Operation\TranscribeCallRecording::class]),
			Operation\ScoreCallV2::class
				=> isset($unfinishedSteps[Operation\TranscribeCallRecording::class])
					|| isset($unfinishedSteps[Operation\SelectCallScoreScript::class]),
			default => false,
		}
		;
	}

	public function normalizeContext(StepContext $context): StepContext
	{
		$activity = Container::getInstance()->getActivityBroker()->getById($context->getActivityId());
		$extra = [];
		foreach ([
			'originalActivityId', 'sourceOwnerTypeId', 'sourceOwnerId', 'targetOwnerTypeId', 'targetOwnerId',
			'assessmentSettingsId', 'fillFieldsEntityAllowed', 'triggerDirection',
		] as $key)
		{
			$value = $context->getExtra($key);
			if ($value !== null)
			{
				$extra[$key] = $value;
			}
		}

		if ($context->getExtra('analyticsSource') === Dictionary::ELEMENT_DROP_MENU)
		{
			$extra['analyticsSource'] = Dictionary::ELEMENT_DROP_MENU;
		}

		return new StepContext(
			$context->getActivityId(), $context->getUserId(), $context->getScenarioName(), true,
			is_array($activity) ? ($activity['PROVIDER_ID'] ?? null) : null, $context->getManualTarget(), $extra,
		);
	}

	public static function fingerprint(Result $result): string
	{
		$target = $result->getTarget();

		return hash('sha256', Json::encode([
			$result->getTypeId(), $result->getJobId(), $result->getParentJobId(),
			$target?->getEntityTypeId(), $target?->getEntityId(), $result->isPending(), $result->isSuccess(),
			$result->getUserId(), $result->getOperationStatus(), $result->getRetryCount(), $result->getNextTypeId(),
			$result->isManualLaunch(), $result->getFillFieldsEntityAllowedSnapshot(), $result->getLanguageId(),
			$result->getPayload(),
		]));
	}

	private function readSettings(StepContext $context): array
	{
		$permissions = [];
		foreach (PermissionMap::ORDER as $permission)
		{
			$setting = PermissionMap::setting($permission);
			$permissions[$permission] = $setting === null || AIManager::isEnabledInGlobalSettings($setting);
		}

		$target = $context->getManualTarget() ?? AccessGuard::sourceOwner($context);
		$fillFieldsAllowed = $target !== null
			&& CopilotSettings::getCurrent()->isFillFieldsEnabledFor($target->getEntityTypeId())
		;

		return [
			'permissions' => $permissions,
			'fillFieldsEntityAllowed' => $fillFieldsAllowed,
			'audioEngineConfigured' => AIManager::isCallTranscriptionEngineConfigured(),
			'callScoringV2' => AIManager::isCallScoringV2Enabled(),
		];
	}

	private function v2Steps(StepContext $context, string $entryKind, ?int $scriptId, array $settings): array
	{
		$transcript = $this->resolver->resolve(Operation\TranscribeCallRecording::class, $context);
		$summary = $this->resolver->resolve(Operation\SummarizeCallTranscription::class, $context);
		$timelinePrerequisites = $entryKind === AccessGuard::ENTRY_TIMELINE
			&& ($summary === null || $summary->isPending())
		;
		$triggerPipeline = $transcript === null || (!$transcript->isPending() && !$transcript->isSuccess());
		$includeSummary = $settings['permissions']['SUMMARIZE']
			&& ($timelinePrerequisites || ($triggerPipeline && $this->triggerSummaryEnabled($context)))
		;
		$pipeline = $this->registry->getByName(Operation\Scenario::CALL_SCORING_V2_SCENARIO)
			?->resolveSteps($context->getActivityProvider()) ?? []
		;
		$steps = array_values(array_filter($pipeline, static fn(string $step): bool =>
			$step !== Operation\SummarizeCallTranscription::class || $includeSummary
		));
		if ($scriptId === null)
		{
			$scoreIndex = array_search(Operation\ScoreCallV2::class, $steps, true);
			if ($scoreIndex !== false)
			{
				array_splice($steps, $scoreIndex, 0, [Operation\SelectCallScoreScript::class]);
			}
		}

		return $steps;
	}

	private function triggerSummaryEnabled(StepContext $context): bool
	{
		$target = (new TargetResolver())->findTarget($context->getActivityId());
		if ($target === null)
		{
			return false;
		}
		$settings = FillFieldsSettings::get($target->getEntityTypeId(), $target->getCategoryId());
		$activity = Container::getInstance()->getActivityBroker()->getById($context->getActivityId());
		$direction = (int)($activity['DIRECTION'] ?? 0);
		$resolver = new ScenarioOverrideResolver();
		$codes = [AutomationScenarioRegistry::SCENARIO_SUMMARIZE, AutomationScenarioRegistry::SCENARIO_FILL_FIELDS];
		foreach ($codes as $code)
		{
			$channel = AutomationScenarioRegistry::CHANNEL_CALL;
			if (
				$resolver->isScenarioStepActive($settings, $code, $channel, $direction)
				&& $resolver->isCallPrerequisiteActive($settings, $code, $channel, $direction)
			)
			{
				return true;
			}
		}

		return false;
	}
}
