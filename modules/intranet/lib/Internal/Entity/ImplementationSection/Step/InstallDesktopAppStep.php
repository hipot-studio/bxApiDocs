<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

use Bitrix\Intranet\Internal\Service\Platform\UsageChecker;

final class InstallDesktopAppStep extends Step
{
	public const CODE = 'install_desktop_app';

	public function getAction(): ?Action
	{
		return Action::desktopDownload();
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		return $responsibleId !== null && (new UsageChecker())->isDesktopApplicationUsedByUserId($responsibleId);
	}
}
