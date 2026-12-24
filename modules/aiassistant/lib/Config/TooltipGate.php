<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

use Bitrix\AiAssistant\Config\Dto\TooltipGateDecisionDto;
use Bitrix\AiAssistant\Config\Enum\TooltipGateLevel;
use Bitrix\Main\Config\Option;

/**
 * Decides whether a tooltip may be shown, level by level: `Feature` answers whether an option
 * is on, this gate answers whether this very tooltip passes. Levels 1-3 apply only on a portal
 * with the new BitrixGPT, a level 4 personal option applies anyway, and the portal zone
 * restriction outranks them all.
 */
final class TooltipGate
{
	private const MODULE_NAME = 'aiassistant';
	private const ENABLE_TOOLTIP_TRIGGERS = 'enable_tooltip_triggers';
	private const ENABLE_LEGACY_MARTA_TOOLTIPS = 'enable_legacy_marta_tooltips';

	/*
	 * Options absent from this list default to 'N'. Level 2 is the exception: the channel is open
	 * out of the box, while every tooltip of levels 3-4 stays closed by its own option.
	 */
	private const OPTION_DEFAULTS = [
		self::ENABLE_TOOLTIP_TRIGGERS => 'Y',
	];

	private static ?TooltipGate $instance = null;

	private function __construct()
	{
	}

	public static function getInstance(): self
	{
		if (self::$instance === null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	/** Levels 1-3 apply only on a portal with the new BitrixGPT; a level 4 personal option applies anyway. */
	public function isHierarchyApplicable(): bool
	{
		return Feature::getInstance()->isBitrixGptV2Available();
	}

	/**
	 * Portal options of the hierarchy, topmost level first: levels 1-2 apply to every trigger code,
	 * level 3 only to the LegacyMartaTooltips group.
	 * Level 4 is absent here: its option is personal to a trigger and lives in TooltipTriggerRegistry.
	 *
	 * @return array<string, TooltipGateLevel>
	 */
	public static function getHierarchyOptions(): array
	{
		return [
			Feature::ENABLE_COPILOT_TRIGGERS => TooltipGateLevel::Triggers,
			self::ENABLE_TOOLTIP_TRIGGERS => TooltipGateLevel::Tooltips,
			self::ENABLE_LEGACY_MARTA_TOOLTIPS => TooltipGateLevel::LegacyMartaTooltips,
		];
	}

	/** Default of a gate option, so that a reader outside the gate shows the same state as the resolver. */
	public static function getOptionDefault(string $option): string
	{
		return self::OPTION_DEFAULTS[$option] ?? 'N';
	}

	public function resolveChannelDecision(): TooltipGateDecisionDto
	{
		/*
		 * The zone check goes first on purpose: isHierarchyApplicable() is false in a zone
		 * where AI is forbidden, so the reversed order would report the ban as "hierarchy off"
		 * and allow the tooltip instead of denying it with PortalRestricted.
		 */
		if (!Restriction::getInstance()->isAvailable())
		{
			return TooltipGateDecisionDto::deny(TooltipGateLevel::PortalRestricted);
		}

		if (!$this->isHierarchyApplicable())
		{
			return TooltipGateDecisionDto::allow();
		}

		return $this->resolveChannelLevels();
	}

	public function resolveDecision(string $triggerCode): TooltipGateDecisionDto
	{
		if (!Restriction::getInstance()->isAvailable())
		{
			return TooltipGateDecisionDto::deny(TooltipGateLevel::PortalRestricted);
		}

		$level = TooltipTriggerRegistry::getLevel($triggerCode);

		if (!$this->isHierarchyApplicable())
		{
			/*
			 * Levels 1-3 belong to the new BitrixGPT and do not apply here, but the personal option
			 * of a trigger is a switch of its own: it keeps its tooltip closed on any portal.
			 */
			return $level === TooltipGateLevel::IndividualTrigger
				? $this->resolveIndividualTrigger($triggerCode)
				: TooltipGateDecisionDto::allow();
		}

		$channelDecision = $this->resolveChannelLevels();
		if (!$channelDecision->allowed)
		{
			return $channelDecision;
		}

		if ($level === TooltipGateLevel::LegacyMartaTooltips)
		{
			return $this->getOptionValue(self::ENABLE_LEGACY_MARTA_TOOLTIPS) === 'Y'
				? TooltipGateDecisionDto::allow()
				: TooltipGateDecisionDto::deny($level);
		}

		if ($level === TooltipGateLevel::IndividualTrigger)
		{
			return $this->resolveIndividualTrigger($triggerCode);
		}

		return TooltipGateDecisionDto::allow();
	}

	/** Levels 1-2 alone, for a caller that already knows the hierarchy applies. */
	private function resolveChannelLevels(): TooltipGateDecisionDto
	{
		if (!Feature::getInstance()->isCopilotTriggersEnabled())
		{
			return TooltipGateDecisionDto::deny(TooltipGateLevel::Triggers);
		}

		if ($this->getOptionValue(self::ENABLE_TOOLTIP_TRIGGERS) !== 'Y')
		{
			return TooltipGateDecisionDto::deny(TooltipGateLevel::Tooltips);
		}

		return TooltipGateDecisionDto::allow();
	}

	private function resolveIndividualTrigger(string $triggerCode): TooltipGateDecisionDto
	{
		$optionName = TooltipTriggerRegistry::getOptionName($triggerCode);

		// A trigger without its own option is a configuration error: keep the tooltip closed.
		if ($optionName === null || $this->getOptionValue($optionName) !== 'Y')
		{
			return TooltipGateDecisionDto::deny(TooltipGateLevel::IndividualTrigger);
		}

		return TooltipGateDecisionDto::allow();
	}

	private function getOptionValue(string $option): string
	{
		return (string)Option::get(self::MODULE_NAME, $option, self::getOptionDefault($option));
	}
}
