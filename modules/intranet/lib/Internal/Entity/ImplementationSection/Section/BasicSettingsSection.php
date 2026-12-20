<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Section;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\BuyPlanStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\ConfigureDepartmentPresetsStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\ConfigureMenuStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\ConfigureStructureStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\InstallDesktopAppStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\InstallMobileAppStep;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\InviteUsersStep;

class BasicSettingsSection extends Section
{
	public const MODULE_ID = 'intranet';
	public const CODE = 'base';

	public function __construct()
	{
		parent::__construct(
			self::MODULE_ID,
			self::CODE,
			[
				new Subsection('first_steps', [
					new BuyPlanStep(),
					new InviteUsersStep(),
					new ConfigureStructureStep(),
				], false),
				new Subsection('mobile_app', [
					new InstallMobileAppStep(),
					new InstallDesktopAppStep(),
				], false),
				new Subsection('additional', [
					new ConfigureMenuStep(),
					new ConfigureDepartmentPresetsStep(),
				], false),
			],
		);
	}
}
