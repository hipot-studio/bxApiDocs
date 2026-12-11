<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing;

enum MarketingFacts: string
{
	case PortalFacts = Fact\PortalFacts::class;
	case UserFacts = Fact\UserFacts::class;
	case ActionFacts = Fact\ActionFacts::class;
	case PermissionFacts = Fact\PermissionFacts::class;
}
