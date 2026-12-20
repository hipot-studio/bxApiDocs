<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

use Bitrix\Intranet\Internal\Service\Platform\UsageChecker;

final class InstallMobileAppStep extends Step
{
	public const CODE = 'install_mobile_app';

	public function getAction(): ?Action
	{
		return Action::mobileAuth();
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		return $responsibleId !== null && (new UsageChecker())->isMobileUsedByUserId($responsibleId);
	}
}
