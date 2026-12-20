<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection;

use Bitrix\Intranet\Entity\Collection\UserCollection;
use Bitrix\Intranet\Internal\Integration\Main\Integrator\IntegratorInfoDto;

final class Page
{
	public function __construct(
		public readonly PortalState $state,
		public readonly UserCollection $responsibles,
		public readonly IntegratorInfoDto $integrator,
		public readonly bool $onboarding,
	)
	{
	}
}
