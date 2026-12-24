<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

use Bitrix\AiAssistant\Config\Enum\TooltipGateLevel;

/**
 * Maps a trigger code to the tooltip gate level it belongs to, and, for `IndividualTrigger`
 * codes only, to the portal option that opens exactly this trigger.
 *
 * A code outside the registry has no level: it passes levels 1-2 and is not blocked here.
 * Launch banner codes stay out of the registry on purpose: they live in the direct channel
 * and never produce a tooltip.
 */
final class TooltipTriggerRegistry
{
	private const TRIGGER_LEVELS = [
		'aiassistant.first-msg' => TooltipGateLevel::LegacyMartaTooltips,
		'aiassistant.first-msg-with-widget' => TooltipGateLevel::LegacyMartaTooltips,
		'aiassistant.first-msg-mobile' => TooltipGateLevel::LegacyMartaTooltips,
		'aiassistant.first-msg-crm' => TooltipGateLevel::IndividualTrigger,
		'aiassistant.first-msg-after-crm' => TooltipGateLevel::IndividualTrigger,
		'aiassistant.first-deal' => TooltipGateLevel::IndividualTrigger,
		'crm.onboarding-crm-setup' => TooltipGateLevel::IndividualTrigger,
	];

	/** Every `IndividualTrigger` code above must have an option here, otherwise its tooltip stays closed. */
	private const TRIGGER_OPTIONS = [
		'aiassistant.first-msg-crm' => 'enable_trigger_first_msg_crm',
		'aiassistant.first-msg-after-crm' => 'enable_trigger_first_msg_after_crm',
		'aiassistant.first-deal' => 'enable_trigger_first_deal',
		'crm.onboarding-crm-setup' => 'enable_trigger_crm_onboarding_setup',
	];

	/**
	 * Every code the registry knows, in declaration order.
	 *
	 * @return list<string>
	 */
	public static function getTriggerCodes(): array
	{
		return array_keys(self::TRIGGER_LEVELS);
	}

	public static function getLevel(string $triggerCode): ?TooltipGateLevel
	{
		return self::TRIGGER_LEVELS[$triggerCode] ?? null;
	}

	public static function getOptionName(string $triggerCode): ?string
	{
		return self::TRIGGER_OPTIONS[$triggerCode] ?? null;
	}
}
