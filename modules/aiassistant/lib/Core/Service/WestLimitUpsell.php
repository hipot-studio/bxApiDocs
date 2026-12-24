<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AI\Facade\Portal;
use Bitrix\AiAssistant\Core\Dto\WestLimitMessageDto;
use Bitrix\AiAssistant\Core\Enum\ErrorMessage;
use Bitrix\AiAssistant\Core\Enum\VibePlusLimitState;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\Main\Localization\Loc;
use Closure;

Loc::loadMessages(__FILE__);

final class WestLimitUpsell
{
	private const WEST_TARIFF_PROMOTER = 'limit_copilot';
	private const VIBE_PLUS_TARIFF_PROMOTER = 'limit_why_pay_tariff_vibe';

	// Baas/BaasMarket messages carry their own upsell CTA, so the west
	// variant exists only for plain limit errors (mirrors ai/lib/Engine.php
	// where _BAAS and _BAAS_RATE_LIMIT are excluded)
	private const WEST_MESSAGE_KEYS = [
		ErrorMessage::QueryLimitExceeded->value => 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_WEST',
		ErrorMessage::QueryLimitExceededCallAdmin->value => 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_CALL_ADMIN_WEST',
	];

	private const VIBE_TECHNICAL_LIMIT_MESSAGE_KEYS = [
		ErrorMessage::QueryLimitExceeded->value => 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_VIBE_TECH_WEST',
		ErrorMessage::QueryLimitExceededCallAdmin->value => 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_VIBE_TECH_CALL_ADMIN_WEST',
	];

	private readonly Closure $westZoneProvider;
	private readonly Closure $vibePlusPolicyActiveProvider;
	private readonly Closure $onVibePlusProvider;
	private readonly Closure $currentEditionActiveProvider;
	private readonly Closure $demoAvailableProvider;

	public function __construct(
		?Closure $westZoneProvider = null,
		?Closure $vibePlusPolicyActiveProvider = null,
		?Closure $onVibePlusProvider = null,
		?Closure $currentEditionActiveProvider = null,
		?Closure $demoAvailableProvider = null,
	)
	{
		$this->westZoneProvider = $westZoneProvider ?? static fn(): bool => Portal::isWestZone();
		$this->vibePlusPolicyActiveProvider = $vibePlusPolicyActiveProvider
			?? static fn(): bool => PortalDetails::isVibePlusTariffLineAvailable();
		$this->onVibePlusProvider = $onVibePlusProvider ?? static fn(): bool => PortalDetails::isOnVibePlus();
		$this->currentEditionActiveProvider = $currentEditionActiveProvider
			?? static fn(): bool => PortalDetails::isCurrentEditionActive();
		$this->demoAvailableProvider = $demoAvailableProvider ?? static fn(): bool => PortalDetails::isDemoAvailable();
	}

	/**
	 * Vibe+ state of the portal. Gate is the active Vibe+ policy;
	 * everything outside it keeps the pre-Vibe+ behaviour.
	 *
	 * The west zone is NOT part of this gate: the state resolves on a non-west portal too, and it is
	 * resolveLimitMessage() that keeps such a portal on its pre-Vibe+ message. A caller that resolves
	 * the state on its own must check the zone as well.
	 */
	public function resolveState(): VibePlusLimitState
	{
		if (!($this->vibePlusPolicyActiveProvider)())
		{
			return VibePlusLimitState::NotApplicable;
		}

		if (($this->onVibePlusProvider)() && ($this->currentEditionActiveProvider)())
		{
			return VibePlusLimitState::TechnicalLimit;
		}

		return ($this->demoAvailableProvider)()
			? VibePlusLimitState::BuyWithDemo
			: VibePlusLimitState::BuyWithoutDemo;
	}

	/**
	 * Returns the limit message of the resolved Vibe+ state together with the support button flag,
	 * or null when the case has no west variant, the phrase is missing or the portal is outside the
	 * west zone - outside it no variant applies, Vibe+ included, and the caller falls back to the
	 * regular message.
	 *
	 * $isBaasLimit tells that BAAS governs the limit on this portal, which keeps the Vibe+
	 * states away regardless of the state resolved from the tariff.
	 */
	public function resolveLimitMessage(
		ErrorMessage $case,
		array $replacements = [],
		bool $isBaasLimit = false,
	): ?WestLimitMessageDto
	{
		if (!isset(self::WEST_MESSAGE_KEYS[$case->value]))
		{
			return null;
		}

		// Two reasons to leave the portal with the pre-Vibe+ variant. BAAS has its own upsell whether
		// its package is active or not, so such a portal must not be sent to another product (mirrors
		// the _BAAS suffixes excluded in ai/lib/Engine.php). And the gate reads the monetization model
		// from the controller group name while isWestZone() reads the license region: on an empty group
		// name the two disagree, and the zone decides, the way it did before Vibe+.
		$isVibePlusApplicable = !$isBaasLimit && ($this->westZoneProvider)();
		$state = $isVibePlusApplicable ? $this->resolveState() : VibePlusLimitState::NotApplicable;

		return $state === VibePlusLimitState::NotApplicable
			? $this->buildWestMessage($case, $replacements)
			: $this->buildVibePlusMessage($state, $case, $replacements);
	}

	private function buildWestMessage(ErrorMessage $case, array $replacements): ?WestLimitMessageDto
	{
		if (!($this->westZoneProvider)())
		{
			return null;
		}

		$replacements['#LINK#'] = $this->getPromoterLink(self::WEST_TARIFF_PROMOTER);

		return $this->buildMessage(
			self::WEST_MESSAGE_KEYS[$case->value],
			$replacements,
			VibePlusLimitState::NotApplicable,
			null,
			false,
		);
	}

	private function buildVibePlusMessage(
		VibePlusLimitState $state,
		ErrorMessage $case,
		array $replacements,
	): ?WestLimitMessageDto
	{
		if ($state === VibePlusLimitState::TechnicalLimit)
		{
			// The way out is the support button, so no tariff promoter is offered here.
			return $this->buildMessage(
				self::VIBE_TECHNICAL_LIMIT_MESSAGE_KEYS[$case->value],
				$replacements,
				$state,
				null,
				false,
			);
		}

		$replacements['#LINK#'] = $this->getPromoterLink(self::VIBE_PLUS_TARIFF_PROMOTER);
		$messageKey = $state === VibePlusLimitState::BuyWithDemo
			? 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_VIBE_BUY_DEMO_WEST'
			: 'AIASSISTANT_QUERY_LIMIT_EXCEEDED_VIBE_BUY_WEST';

		return $this->buildMessage(
			$messageKey,
			$replacements,
			$state,
			self::VIBE_PLUS_TARIFF_PROMOTER,
			true,
		);
	}

	private function buildMessage(
		string $messageKey,
		array $replacements,
		VibePlusLimitState $state,
		?string $sliderCode,
		bool $suppressSupportButton,
	): ?WestLimitMessageDto
	{
		$message = Loc::getMessage($messageKey, $replacements);

		return is_string($message) && $message !== ''
			? new WestLimitMessageDto($message, $state, $sliderCode, $suppressSupportButton)
			: null;
	}

	private function getPromoterLink(string $promoter): string
	{
		return '/online/?FEATURE_PROMOTER=' . $promoter;
	}
}
