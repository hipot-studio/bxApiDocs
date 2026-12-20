<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

final class ConfigureDepartmentPresetsStep extends Step
{
	public const CODE = 'configure_department_presets';

	public function getAction(): ?Action
	{
		return Action::open('/company/structure.php');
	}

	public function isDisabled(): bool
	{
		return true;
	}
}
