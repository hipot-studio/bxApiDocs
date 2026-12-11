<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing;

enum MarketingRules: string
{
	case SupportBannersRuleSet = Rule\SupportBannersRuleSet::class;
	case ManifestBannerRuleSet = Rule\ManifestBannerRuleSet::class;
}
