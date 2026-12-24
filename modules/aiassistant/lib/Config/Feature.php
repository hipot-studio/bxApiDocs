<?php

namespace Bitrix\AiAssistant\Config;

use Bitrix\AiAssistant\Definition\ToolManager;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Public\Features\McpTokenManagement;
use Bitrix\AiAssistant\Public\Features\McpTokenScopes;
use Bitrix\AiAssistant\Public\Features\NativeMarkdown;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Im\Public\Features\LegacyFeatureFlagRegistry;
use Bitrix\Main;
use Bitrix\Im\V2\Application\Features as ImFeatures;
use Bitrix\Main\Config\Feature as MainFeature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class Feature
{
	private const MODULE_NAME = 'aiassistant';
	private const SUGGESTS_ENABLED_OPTION_NAME = 'flag_suggests_enabled';
	private const CONTEXTUAL_SUGGESTS_ENABLED_OPTION_NAME = 'flag_contextual_suggests_enabled';
	private const BITRIX_MCP_ENABLED_OPTION_NAME = 'bitrix_mcp_enabled';
	private const BITRIXGPT_V2_ENABLED = 'bitrixgpt_v2_enabled';
	private const CONTEXTUAL_STATUS_V2_UI_ENABLED_OPTION_NAME = 'contextual_status_v2_ui_enabled';
	private const COMBINE_ALL_TOOLS_TO_DEFAULT_AGENT_OPTION_NAME = 'combine-all-tools-to-default-agent';
	// Public for TooltipGate: the same option is level 1 of the tooltip hierarchy.
	public const ENABLE_COPILOT_TRIGGERS = 'enable_copilot_triggers';
	private const LAUNCH_BANNER_TARGETING_ENABLED = 'launch_banner_targeting_enabled';
	private const WELCOME_MESSAGE_ENABLED = 'welcome_message_enabled';
	private const WEB_SEARCH_ENABLED_OPTION_NAME = 'web_search_enabled';
	private const SIMPLE_AGENTIC_RUNTIME_ENABLED_OPTION_NAME = 'simple_agentic_runtime_enabled';
	private const SIMPLE_CONTEXT_ENABLED_OPTION_NAME = 'simple_context_enabled';
	private const SIMPLE_CHAT_WEB_SEARCH_ENABLED_OPTION_NAME = 'simple_chat_web_search_enabled';
	private const SIMPLE_CHAT_NATIVE_IMAGES_ENABLED_OPTION_NAME = 'simple_chat_native_images_enabled';
	private const INLINE_ROUTER_STICKY_ENABLED_OPTION_NAME = 'inline_router_sticky_enabled';
	private const SITES_AI_FORCE_AGENT_MODE_ENABLED_OPTION_NAME = 'sites_ai_force_agent_mode_enabled';
	private const BITRIXGPT_STOP_GENERATION_AVAILABLE_OPTION_NAME = 'bitrixgpt_stop_generation_available';
	private const AI_REQUEST_TEMPLATES_AVAILABLE_OPTION_NAME = 'ai_request_templates_available';
	private const IMAGE_GENERATION_ENABLED_OPTION_NAME = 'image_generation_enabled';
	private const MESSAGE_VOTE_FEEDBACK_ENABLED_OPTION_NAME = 'flag_message_vote_feedback_enabled';
	private const FORM_FEEDBACK_ENABLED_OPTION_NAME = 'flag_form_feedback_enabled';
	private const AGENT_FEEDBACK_SURVEY_ENABLED_OPTION_NAME = 'flag_agent_feedback_survey_enabled';
	private const BP_NODE_V2_ENABLED_OPTION_NAME = 'bp_node_v2_enabled';
	private const BP_NODE_V2_JSON_ENABLED_OPTION_NAME = 'bp_node_v2_json_enabled';
	private const BP_NODE_V2_SERVICE_URL_OPTION_NAME = 'node_service_url_v2';
	private const WEB_SEARCH_DEEP_MODE_ENABLED_OPTION_NAME = 'web_search_deep_mode_enabled';
	private const WEB_SEARCH_USER_PAGES_ENABLED_OPTION_NAME = 'web_search_user_pages_enabled';
	private const SCHEDULED_TASKS_ENABLED_OPTION_NAME = 'scheduled_tasks_enabled';
	// Public like the MCP server names below: the drift guards of the flag page reference the
	// retired names through the constants, not literals.
	public const MCP_TOKEN_SCOPES_ENABLED_OPTION_NAME = 'enable_mcp_token_scopes';
	public const MCP_TOKEN_MANAGEMENT_ENABLED_OPTION_NAME = 'enable_mcp_token_management';
	// Public for the developer flag page: its registry has to name these four, and while they
	// were literals the drift guard of the registry could not see them.
	public const ENABLE_1C_MCP_SERVER_OPTION_NAME = 'enable_1c_mcp_server';
	public const ENABLE_SMARTWAY_MCP_SERVER_OPTION_NAME = 'enable_smartway_mcp_server';
	public const ENABLE_GMAIL_MCP_SERVER_OPTION_NAME = 'enable_gmail_mcp_server';
	public const ENABLE_GDRIVE_MCP_SERVER_OPTION_NAME = 'enable_gdrive_mcp_server';
	// Public for the same reason and for the updater that seeds the option: a code absent from the
	// registry of the page never reaches Option::set().
	public const REMOTE_MCP_REGIONAL_MATRIX_ENABLED_OPTION_NAME = 'remote_mcp_regional_matrix_enabled';
	private const BOX_MCP_SERVER_ENABLED_OPTION_NAME = 'box_mcp_server_enabled';

	private static ?Feature $instance = null;

	public static function getInstance(): self
	{
		if (self::$instance === null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function isBitrixGptV2Available(?string $option = null, string $module = self::MODULE_NAME): bool
	{
		return $this->resolveBitrixGptV2Availability($option, $module, null);
	}

	/**
	 * The portal half of the same gate, asked without the personal one. A background agent runs on
	 * the hit of whoever happened to trigger it, so a decision that outlives the request - whether
	 * this portal gets the Marta bot at all - must not depend on the flag of that one user.
	 */
	public function isBitrixGptV2EnabledForPortal(): bool
	{
		if (!$this->canEnableBitrixGptV2())
		{
			return false;
		}

		return $this->getOptionValue(self::BITRIXGPT_V2_ENABLED, 'N') === 'Y';
	}

	/**
	 * A box with the box profile ships only MCP from this module: its AI chat stays on the ai module,
	 * so neither the portal nor the personal option may switch it to BitrixGPT v2. The mark, not
	 * isBox(), because the company portal and the CI stand are boxes running the full module.
	 */
	private function canEnableBitrixGptV2(): bool
	{
		return Restriction::getInstance()->isAvailable()
			&& Option::get(self::MODULE_NAME, 'box_profile_installed', 'N') !== 'Y'
		;
	}

	/**
	 * The same gate, asked about a named user instead of the current one. A separate method rather
	 * than a third parameter: this signature is public and already overridden (an anonymous Feature
	 * subclass in WebSearchAvailabilityTest declares the two-parameter form), and widening it turns
	 * every such override into an incompatible declaration PHP refuses to load.
	 */
	public function isBitrixGptV2AvailableForUser(
		int $userId,
		?string $option = null,
		string $module = self::MODULE_NAME,
	): bool
	{
		return $this->resolveBitrixGptV2Availability($option, $module, $userId);
	}

	/**
	 * $userId names the user the answer is about. It exists for the paths that finish a turn — the
	 * signature-authenticated callback and the expired-session agent — where there is no authorized
	 * user and \CUserOptions would answer about user 0, disagreeing with the request that started
	 * the turn. Null keeps the current user, which is what every interactive caller means.
	 */
	private function resolveBitrixGptV2Availability(?string $option, string $module, ?int $userId): bool
	{
		if (!$this->canEnableBitrixGptV2())
		{
			return false;
		}

		// \CUserOptions::GetOption takes `false`, not null, for "the current user": null would be
		// cast to user 0 and silently read the portal-wide row instead.
		$userScope = $userId ?? false;

		$isRedesignEnabledForPortal = $this->getOptionValue(self::BITRIXGPT_V2_ENABLED, 'N') === 'Y';
		$isRedesignEnabledForUser =
			\CUserOptions::GetOption(self::MODULE_NAME, self::BITRIXGPT_V2_ENABLED, 'N', $userScope) === 'Y';
		$isRedesignAvailable = $isRedesignEnabledForPortal || $isRedesignEnabledForUser;

		if ($option === null)
		{
			return $isRedesignAvailable;
		}

		if (!$isRedesignAvailable)
		{
			return false;
		}

		$flagClass = null;
		if (
			$module === 'im'
			&& Loader::includeModule('im')
			&& method_exists(LegacyFeatureFlagRegistry::class, 'getFlagClassForOption')
		)
		{
			$flagClass = LegacyFeatureFlagRegistry::getFlagClassForOption($option);
		}

		$isRolloutEnabled = $flagClass === null
			? Option::get($module, $option, 'N') === 'Y'
			: Main\Config\Feature::isEnabled(
				$flagClass,
				$userId === null ? null : new Main\Config\Feature\Context($userId),
			)
		;
		$isOptionEnabledForUser = \CUserOptions::GetOption($module, $option, 'N', $userScope) === 'Y';

		return $isRolloutEnabled || $isOptionEnabledForUser;
	}

	public function isAnswerVersionsEnabled(): bool
	{
		return $this->getOptionValue('bitrixgpt_answer_versions_enabled', 'N') === 'Y'
			&& $this->isBitrixGptV2Available();
	}

	/**
	 * The option is owned by im, so both halves of the stop feature read the same value — but the
	 * gate is per portal OR per user, so "the same value" only holds while both halves ask about the
	 * same user. The paths that finish a turn have no authorized user and must name its initiator.
	 */
	public function isBitrixGptStopGenerationAvailable(): bool
	{
		return $this->isBitrixGptV2Available(self::BITRIXGPT_STOP_GENERATION_AVAILABLE_OPTION_NAME, 'im');
	}

	/** Same gate, asked about the initiator of a turn rather than about whoever is logged in. */
	public function isBitrixGptStopGenerationAvailableForUser(int $userId): bool
	{
		return $this->isBitrixGptV2AvailableForUser(
			$userId,
			self::BITRIXGPT_STOP_GENERATION_AVAILABLE_OPTION_NAME,
			'im',
		);
	}

	/**
	 * The scenario library. The option is owned by this module: the library itself lives here, and the
	 * key is meant to gather the roll-out, the region, the tariff and the consents in one place. The
	 * messenger only asks — it declares nothing of its own about the library.
	 */
	public function isAiRequestTemplatesAvailable(): bool
	{
		return $this->isBitrixGptV2Available(self::AI_REQUEST_TEMPLATES_AVAILABLE_OPTION_NAME);
	}

	public function isContextualStatusSupported(): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		return $this->isBitrixGptV2Available(self::CONTEXTUAL_STATUS_V2_UI_ENABLED_OPTION_NAME);
	}

	public function isBitrixMCPDisabled(): bool
	{
		return !$this->isBitrixMCPEnabled();
	}

	public function isBitrixMCPEnabled(): bool
	{
		if (!Restriction::getInstance()->isAvailable())
		{
			return false;
		}

		return $this->getOptionValue(self::BITRIX_MCP_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isRemoteMCPEnabled(): bool
	{
		return RemoteMcpFeature::getInstance()->isFeatureOn();
	}

	/**
	 * The page, the list of connections and revoking belong to every box installation: a box is
	 * out of reach of the rollout controller, so the installation kind is the whole of this level.
	 */
	public function isBoxMcpServerAvailable(): bool
	{
		return $this->isBoxInstallation();
	}

	protected function isBoxInstallation(): bool
	{
		return PortalDetails::isBox();
	}

	/**
	 * The administrator switch, default off. Turning it off closes the protocol endpoint and
	 * token issuing at once; already issued tokens survive and come back to life when it is
	 * turned on again.
	 */
	public function isBoxMcpServerEnabled(): bool
	{
		return $this->isBoxMcpServerAvailable()
			&& $this->getOptionValue(self::BOX_MCP_SERVER_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isMCPDisabled(): bool
	{
		return !$this->isMCPEnabled();
	}

	public function isMCPEnabled(): bool
	{
		return $this->isBitrixMCPEnabled() || $this->isRemoteMCPEnabled();
	}

	public function isSuggestsEnabled(): bool
	{
		return $this->getOptionValue(self::SUGGESTS_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isContextualSuggestsEnabled(): bool
	{
		return $this->getOptionValue(self::CONTEXTUAL_SUGGESTS_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isCreateTasksToolEnabled(int $userId): bool
	{
		return $this->isTasksToolAvailable($userId, 'create_task');
	}

	public function isUpdateTasksToolEnabled(int $userId): bool
	{
		return $this->isTasksToolAvailable($userId, 'update_task');
	}

	public function isSearchTasksToolEnabled(int $userId): bool
	{
		return $this->isTasksToolAvailable($userId, 'search_tasks');
	}

	public function isCombineAllToolToDefaultAgentEnabled(): bool
	{
		return $this->getOptionValue(self::COMBINE_ALL_TOOLS_TO_DEFAULT_AGENT_OPTION_NAME, 'N') === 'Y';
	}

	public function isNativeMarkdownEnabled(): bool
	{
		if (!Main\Config\Feature::isEnabled(NativeMarkdown::class, new Main\Config\Feature\Context()))
		{
			return false;
		}

		if (!$this->isBitrixGptV2Available())
		{
			return false;
		}

		// The IM Markdown decoder is gated separately; without it native Markdown
		// would reach the client as plain text.
		return Loader::includeModule('im') && ImFeatures::isMarkdownAvailable();
	}

	public function isWebSearchEnabled(): bool
	{
		return $this->getOptionValue(self::WEB_SEARCH_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	/**
	 * Gates the deep search toggle in the bizproc node form only. Execution of an already saved node
	 * never asks about it: the flag rolls the control out, it is not a kill switch for the mode.
	 */
	public function isWebSearchDeepModeEnabled(): bool
	{
		return $this->getOptionValue(self::WEB_SEARCH_DEEP_MODE_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	/** Shipped off: PHP can be installed before Marta learns the new page modes. */
	public function isWebSearchUserPagesEnabled(): bool
	{
		return $this->getOptionValue(self::WEB_SEARCH_USER_PAGES_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isMessageVoteFeedbackEnabled(): bool
	{
		return $this->getOptionValue(self::MESSAGE_VOTE_FEEDBACK_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isFormFeedbackEnabled(): bool
	{
		return $this->getOptionValue(self::FORM_FEEDBACK_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isAgentFeedbackSurveyEnabled(): bool
	{
		return $this->getOptionValue(self::AGENT_FEEDBACK_SURVEY_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isSimpleAgenticRuntimeEnabled(): bool
	{
		return $this->getOptionValue(self::SIMPLE_AGENTIC_RUNTIME_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isSimpleContextEnabled(): bool
	{
		return $this->getOptionValue(self::SIMPLE_CONTEXT_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	/**
	 * Single gate for the structural context: the master gate of the simple runtime opens it as
	 * before, and `simple_context_enabled` opens it without switching the runtime.
	 */
	public function isSimpleContextAvailable(): bool
	{
		return $this->isSimpleContextEnabled() || $this->isSimpleAgenticRuntimeEnabled();
	}

	public function isSimpleChatWebSearchEnabled(): bool
	{
		return $this->getOptionValue(self::SIMPLE_CHAT_WEB_SEARCH_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isSimpleChatNativeImagesEnabled(): bool
	{
		return $this->getOptionValue(self::SIMPLE_CHAT_NATIVE_IMAGES_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isImageGenerationEnabled(): bool
	{
		return $this->getOptionValue(self::IMAGE_GENERATION_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	/**
	 * The single answer to "the agent can draw right now". Image generation is the portal switch of
	 * the feature, but on the new agentic runtime drawing goes through the native image tool, so
	 * there the tool has to be on as well: with it off the runtime has nothing to draw with.
	 */
	public function isImageDrawingAvailable(): bool
	{
		if (!$this->isImageGenerationEnabled())
		{
			return false;
		}

		return !$this->isSimpleAgenticRuntimeEnabled() || $this->isSimpleChatNativeImagesEnabled();
	}

	public function isBpNodeV2Available(): bool
	{
		if ($this->getOptionValue(self::BP_NODE_V2_ENABLED_OPTION_NAME, 'N') !== 'Y')
		{
			return false;
		}

		// v2 runs on its own endpoint only: without the service url there is nothing to route to.
		return (string)$this->getOptionValue(self::BP_NODE_V2_SERVICE_URL_OPTION_NAME, '') !== '';
	}

	public function isBpNodeV2JsonEnabled(): bool
	{
		return $this->getOptionValue(self::BP_NODE_V2_JSON_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isInlineRouterStickyEnabled(): bool
	{
		return $this->getOptionValue(self::INLINE_ROUTER_STICKY_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isSitesAiForceAgentModeEnabled(): bool
	{
		return $this->getOptionValue(self::SITES_AI_FORCE_AGENT_MODE_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	public function isScheduledTasksEnabled(): bool
	{
		return $this->getOptionValue(self::SCHEDULED_TASKS_ENABLED_OPTION_NAME, 'N') === 'Y';
	}

	/**
	 * The gate is the feature flag. The class_exists() guard is not decorative - it covers a
	 * portal where the flag file is not deployed yet, and FeatureManager answers true for a flag
	 * class it cannot resolve, which would open a gate that ships disabled. The parent
	 * ReleaseTrackedFlag needs no check: the aiassistant dependency on ai guarantees it. The
	 * empty context is the contract as well: a bearer request without a session must get the
	 * answer of a session one.
	 */
	public function isMcpTokenScopesEnabled(): bool
	{
		return class_exists(McpTokenScopes::class)
			&& MainFeature::isEnabled(McpTokenScopes::class, new Context());
	}

	/**
	 * Ships enabled: the switch is not a rollout gate but the way to take back the withdrawal of
	 * remote MCP access on a single portal without reverting the code. Switched off, the regional
	 * policy of remote MCP applies to no region at all and the behaviour becomes exactly the
	 * previous one, the shown section in `by/kz/uz` included.
	 *
	 * @see \Bitrix\AiAssistant\RemoteMcp\Service\RegionalAvailabilityPolicy
	 */
	public function isRemoteMcpRegionalMatrixEnabled(): bool
	{
		return $this->getOptionValue(self::REMOTE_MCP_REGIONAL_MATRIX_ENABLED_OPTION_NAME, 'Y') === 'Y';
	}

	/**
	 * Confirmed readiness of the network side of the token management, not a stop switch of the
	 * issue: an old network replaces a token instead of keeping the previous ones, so the flag
	 * is turned on only after the network release. To stop the issue, the scopes flag is turned
	 * off while this one stays on, otherwise independent connections would start being replaced
	 * again.
	 */
	public function isMcpTokenManagementEnabled(): bool
	{
		return class_exists(McpTokenManagement::class)
			&& MainFeature::isEnabled(McpTokenManagement::class, new Context());
	}

	/**
	 * A box has no network side to wait for, so its connections page is open by the installation
	 * kind alone. One predicate for every entry point into that page.
	 */
	public function isMcpConnectionsPageEnabled(): bool
	{
		return $this->isBoxInstallation() || $this->isMcpTokenManagementEnabled();
	}

	public function isCopilotTriggersEnabled(): bool
	{
		return $this->getOptionValue(self::ENABLE_COPILOT_TRIGGERS, 'N') === 'Y';
	}

	public function isLaunchBannerTargetingEnabled(): bool
	{
		return $this->getOptionValue(self::LAUNCH_BANNER_TARGETING_ENABLED, 'N') === 'Y';
	}

	public function isWelcomeMessageEnabled(): bool
	{
		return $this->getOptionValue(self::WELCOME_MESSAGE_ENABLED, 'N') === 'Y';
	}

	private function isTasksToolAvailable(int $userId, string $toolName): bool
	{
		if (!Loader::includeModule('tasks'))
		{
			return false;
		}

		if (!$this->isCombineAllToolToDefaultAgentEnabled())
		{
			return false;
		}

		$toolManager = ServiceLocator::getInstance()->get(ToolManager::class);

		try
		{
			$tool = $toolManager->getTool(
				$userId,
				moduleId: 'tasks',
				type: 'tool_set',
				definitionName: 'tasks',
				toolName: $toolName,
			);

			return $tool !== null;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function is1cMcpServerEnabled(): bool
	{
		return $this->getOptionValue(self::ENABLE_1C_MCP_SERVER_OPTION_NAME, 'N') === 'Y';
	}

	public function isSmartwayMcpServerEnabled(): bool
	{
		return $this->getOptionValue(self::ENABLE_SMARTWAY_MCP_SERVER_OPTION_NAME, 'N') === 'Y';
	}

	public function isGmailMcpServerEnabled(): bool
	{
		return $this->getOptionValue(self::ENABLE_GMAIL_MCP_SERVER_OPTION_NAME, 'N') === 'Y';
	}

	public function isGdriveMcpServersEnabled(): bool
	{
		return $this->getOptionValue(self::ENABLE_GDRIVE_MCP_SERVER_OPTION_NAME, 'N') === 'Y';
	}

	private function getOptionValue(string $option, mixed $defaultValue)
	{
		return Option::get(self::MODULE_NAME, $option, $defaultValue);
	}
}
