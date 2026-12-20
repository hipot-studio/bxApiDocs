<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Service;

use Bitrix\AI\Context;
use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AI\Public\Dto\ModeSnapshot;
use Bitrix\AI\Public\Features\CompanyAiQuota;
use Bitrix\AI\Public\Exception\CompanyQuotaUnavailableException;
use Bitrix\AI\Service\RequestContext\FeatureTag;
use Bitrix\AiAssistant;
use Bitrix\Bitrix24\Integration\AI\Engine\BaseEngine;
use Bitrix\Call\Settings as CallSettings;
use Bitrix\Crm\Public\Service\CopilotEditorAccess;
use Bitrix\Landing\Copilot\Manager as LandingCopilotManager;
use Bitrix\Landing\Public\Service\CopilotEditorAccess as LandingCopilotEditorAccess;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsDetailsProvider;

final class CompanyQuotaModeService
{
	private const SCENARIOS = [
		'ai.crm.transcribe_call_recording',
		'ai.crm.summarize_call_transcription',
		'ai.crm.generate_client_summary',
		'ai.crm.fill_item_fields_from_call_transcription',
		'ai.crm.analyze_communication',
		'ai.crm.extract_scoring_criteria',
		'ai.crm.generate_call_criteria',
		'ai.crm.generate_call_script_description',
		'ai.crm.generate_call_script_from_dialog',
		'ai.crm.group_suspicious_calls',
		'ai.crm.select_call_score_script',
		'ai.crm.score_call',
		'ai.crm.generate_manager_summary',
		'ai.crm.crm_call_assessment_settings_prompt',
		'ai.crm.fill_repeat_sale_tips',
		'ai.crm.screening_repeat_sale_item',
		'ai.crm.crm_repeat_sale_segment_prompt',
		'ai.crm.crm.messagesender.editor',
		'ai.crm.crm_messagesender_editor',
		'ai.crm.crm_timeline_comment_editor',
		'ai.crm.crm_timeline_todo_editor_add_item',
		'ai.mail.crm_mail_new_message',
		'ai.mail.crm_mail_reply_message',
		'ai.crm.crm_timeline_todo_editor_update_item',
		'ai.crm.uf_richtext',
		'ai.crm.bxhtmled_copilot',
		'ai.mail.crm_mail_subject_message',
		'ai.mail.crm_mail_subject_reply',
		'ai.landing.editor',
		'ai.landing.settings',
		'ai.landing.edit_block_slider',
		'ai.landing.image_site',
		'ai.landing.landing_site_copilot_text',
		'ai.landing.landing_site_copilot_image',
	];

	private const DYNAMIC_SCENARIOS = [
		'~^ai\.crm\.(?:crm_call_assessment_settings_prompt|crm_repeat_sale_segment_prompt)_[0-9]+$~D',
		'~^ai\.crm\.crm_editor-[A-Za-z0-9_-]+$~D',
		'~^ai\.crm\.crm_timeline_(?:comment_editor|todo_editor_add_item|todo_editor_update_item)_[0-9]+$~D',
		'~^ai\.crm\.crm_details_comment_editor_[A-Za-z0-9_-]+$~D',
		'~^ai\.crm\.uf-[A-Za-z0-9_-]+$~D',
	];

	private const FOLLOW_UP_SCENARIOS = [
		'ai.call.TranscribeCallRecord',
		'ai.call.TranscriptionOverview',
		'ai.call.TranscriptionSummary',
		'ai.call.TranscriptionInsights',
		'ai.call.MeetingEvaluationTask',
	];

	private static ?self $instance = null;
	private \WeakMap $contexts;
	private ?ModeSnapshot $portalMode = null;
	private ?ModeSnapshot $followUpMode = null;
	private readonly \Closure $portalInScope;
	private readonly \Closure $desired;
	private readonly \Closure $resolveSwitch;
	private readonly \Closure $modulesReady;
	private readonly \Closure $followUpModulesReady;
	private readonly \Closure $landingAssistantReady;

	public function __construct(
		?\Closure $portalInScope = null,
		?\Closure $desired = null,
		?\Closure $resolveSwitch = null,
		?\Closure $modulesReady = null,
		?\Closure $followUpModulesReady = null,
		?\Closure $landingAssistantReady = null,
	)
	{
		$this->contexts = new \WeakMap();
		$this->portalInScope = $portalInScope ?? self::isPortalInScope(...);
		$this->desired = $desired ?? static fn (): bool => Feature::isEnabled(CompanyAiQuota::class);
		$this->resolveSwitch = $resolveSwitch ?? static fn (): ?array => ServiceLocator::getInstance()
			->get(AiLimitsDetailsProvider::class)->getCompanyEnforcement()
		;
		$this->modulesReady = $modulesReady ?? self::areModulesReady(...);
		$this->followUpModulesReady = $followUpModulesReady ?? self::areFollowUpModulesReady(...);
		$this->landingAssistantReady = $landingAssistantReady ?? self::isLandingAssistantReady(...);
	}

	public static function isPortalInScope(): bool
	{
		return Bitrix24::shouldUseB24()
			&& (Application::getInstance()->getLicense()->getRegion() ?? 'ru') === 'ru';
	}

	public static function isLandingPersonalQuotaEnabled(): bool
	{
		return self::getInstance()->isLandingPersonalQuotaAvailable();
	}

	private function isLandingPersonalQuotaAvailable(): bool
	{
		if (!self::isPortalInScope()
			|| !($this->landingAssistantReady)()
			|| !class_exists(AiAssistant\Public\Features\PersonalSubscriptionBilling::class))
		{
			return false;
		}

		$features = AiAssistant\Config\Feature::getInstance();

		return method_exists($features, 'isPersonalSubscriptionBillingEnabled')
			? $features->isPersonalSubscriptionBillingEnabled()
			: Feature::isEnabled(
				AiAssistant\Public\Features\PersonalSubscriptionBilling::class,
				new \Bitrix\Main\Config\Feature\Context(),
			)
		;
	}

	public static function getInstance(): self
	{
		return self::$instance ??= new self();
	}

	public function resolve(Context $context): ModeSnapshot
	{
		if (!isset($this->contexts[$context]))
		{
			$feature = self::getScenario($context);
			$this->contexts[$context] = match (true)
			{
				$context->getModuleId() === 'landing' && !($this->landingAssistantReady)()
					=> new ModeSnapshot(ModeSnapshot::LEGACY, 0, null),
				$this->isLandingPersonalScenario($context) => new ModeSnapshot(ModeSnapshot::PERSONAL, 0, null),
				in_array($feature, self::FOLLOW_UP_SCENARIOS, true) => $this->resolveFollowUpMode(),
				self::isCompanyFeature($feature) && self::isScenarioReady($context) => $this->resolvePortalMode(),
				default => new ModeSnapshot(ModeSnapshot::LEGACY, 0, null),
			};
		}

		return $this->contexts[$context];
	}

	public function isEffective(Context $context): bool
	{
		return $this->resolve($context)->isCompany();
	}

	public function resolvePortalMode(): ModeSnapshot
	{
		return $this->portalMode ??= $this->resolveMode($this->isRolloutEnabled(...));
	}

	public function resolveFollowUpMode(): ModeSnapshot
	{
		return $this->followUpMode ??= $this->resolveMode($this->isFollowUpRolloutEnabled(...));
	}

	private function resolveMode(\Closure $rolloutEnabled): ModeSnapshot
	{
		try
		{
			if (!$rolloutEnabled())
			{
				return new ModeSnapshot(ModeSnapshot::LEGACY, 0, null);
			}

			$state = ($this->resolveSwitch)();
			if (
				!is_array($state)
				|| !isset($state['mode'], $state['version'])
				|| !is_string($state['mode'])
				|| !is_int($state['version'])
				|| $state['version'] < 0
				|| !array_key_exists('checkedAt', $state)
				|| ($state['checkedAt'] !== null && !is_int($state['checkedAt']))
				|| ($state['mode'] === ModeSnapshot::COMPANY && $state['checkedAt'] === null)
			)
			{
				throw new CompanyQuotaUnavailableException();
			}

			return new ModeSnapshot($state['mode'], $state['version'], $state['checkedAt']);
		}
		catch (\Throwable $exception)
		{
			throw $exception instanceof CompanyQuotaUnavailableException
				? $exception
				: new CompanyQuotaUnavailableException($exception);
		}
	}

	public static function requiresClientAuthorization(Context $context): bool
	{
		$feature = self::getScenario($context);
		$normalizedFeature = FeatureTag::fromContext($context)->value;
		if (
			in_array($feature, self::FOLLOW_UP_SCENARIOS, true)
			|| in_array($normalizedFeature, self::FOLLOW_UP_SCENARIOS, true)
		)
		{
			return self::getInstance()->isFollowUpRolloutEnabled();
		}

		return (
			self::isCompanyFeature($feature) || self::isCompanyFeature($normalizedFeature)
		)
			&& self::getInstance()->isRolloutEnabled()
			&& self::isScenarioReady($context);
	}

	private function isLandingPersonalScenario(Context $context): bool
	{
		return $context->isLandingAgentRequest()
			&& $context->getModuleId() === 'landing'
			&& in_array($context->getContextId(), ['landing_site_copilot_text', 'landing_site_copilot_image'], true)
			&& $context->getUserId() > 0
			&& $this->isLandingPersonalQuotaAvailable()
		;
	}

	private static function isLandingAssistantReady(): bool
	{
		return Loader::includeModule('aiassistant')
			&& method_exists(AiAssistant\External\AiNode\Dto\MartaNodeDto::class, 'withBillingFeature')
			&& class_exists(AiAssistant\Integrations\Rest\SignedChatContextReader::class)
			&& method_exists(AiAssistant\Trigger\Repository\ChatMapRepository::class, 'findEntityIdByChat')
		;
	}

	private static function isScenarioReady(Context $context): bool
	{
		return $context->getModuleId() !== 'landing' || (
			Loader::includeModule('landing')
			&& is_callable([LandingCopilotEditorAccess::class, 'canUse'])
			&& method_exists(LandingCopilotManager::class, 'usesCompanyQuota')
		);
	}

	private function isRolloutEnabled(): bool
	{
		return ($this->portalInScope)() && ($this->desired)() && ($this->modulesReady)();
	}

	private static function areModulesReady(): bool
	{
		return
			Loader::includeModule('crm')
			&& is_callable([CopilotEditorAccess::class, 'canUse'])
			&& self::areQuotaDependenciesReady()
		;
	}

	private function isFollowUpRolloutEnabled(): bool
	{
		return ($this->portalInScope)() && ($this->desired)() && ($this->followUpModulesReady)();
	}

	private static function areFollowUpModulesReady(): bool
	{
		return
			Loader::includeModule('call')
			&& defined(CallSettings::class . '::SUPPORTS_FOLLOW_UP_COMPANY_QUOTA')
			&& self::areQuotaDependenciesReady()
		;
	}

	private static function areQuotaDependenciesReady(): bool
	{
		return
			Loader::includeModule('bitrix24')
			&& defined(BaseEngine::class . '::SUPPORTS_COMPANY_QUOTA_REFUSALS')
			&& Loader::includeModule('vibecodeconnector')
			&& method_exists(AiLimitsDetailsProvider::class, 'getCompanyEnforcement')
			&& method_exists(AiLimitsDetailsProvider::class, 'forCompany')
		;
	}

	private static function getScenario(Context $context): string
	{
		$scenario = $context->getFeatureCode();
		if ($scenario === '')
		{
			$scenario = $context->getContextId();
		}
		return 'ai.' . $context->getModuleId() . '.' . $scenario;
	}

	private static function isCompanyFeature(string $feature): bool
	{
		if (in_array($feature, self::SCENARIOS, true))
		{
			return true;
		}
		foreach (self::DYNAMIC_SCENARIOS as $pattern)
		{
			if (preg_match($pattern, $feature) === 1)
			{
				return true;
			}
		}

		return false;
	}
}
