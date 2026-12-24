<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

/**
 * Why remote MCP is locked on this portal, and what the client opens to unlock it.
 *
 * The values are the wire format the grid, the selector, the mobile screen and the refusal of the
 * connection prefilter already read, so they are not free to change: `tariff-vibe` was added for
 * the west branch of the regional policy, and the other three keep exactly the meaning they had
 * before it - `tariff` still answers for Russia and for portals outside the Vibe+ line-up.
 *
 * The way out of a reason travels either as the article code of the promo slider or as a feature
 * promoter id, never as both: given a promoter id the core computes the article code itself and
 * overwrites the one passed next to it.
 *
 * @see \Bitrix\UI\FeaturePromoter\Code the article code the core builds out of a promoter id
 */
enum LockReason: string
{
	case Disabled = 'disabled';
	case Tariff = 'tariff';
	case NoSubscription = 'no-subscription';
	case TariffVibe = 'tariff-vibe';

	private const VIBE_PLUS_SLIDER_CODE = 'limit_why_pay_tariff_vibe';
	private const MARKET_SUBSCRIPTION_SLIDER_CODE = 'limit_subscription_market_access_buy_marketplus';
	private const REMOTE_MCP_FEATURE_PROMOTER = 'aiassistant_remote_mcp';

	public function getSliderCode(): ?string
	{
		return match ($this)
		{
			self::TariffVibe => self::VIBE_PLUS_SLIDER_CODE,
			self::NoSubscription => self::MARKET_SUBSCRIPTION_SLIDER_CODE,
			self::Disabled, self::Tariff => null,
		};
	}

	public function getSliderFeatureId(): ?string
	{
		return $this === self::Tariff ? self::REMOTE_MCP_FEATURE_PROMOTER : null;
	}
}
