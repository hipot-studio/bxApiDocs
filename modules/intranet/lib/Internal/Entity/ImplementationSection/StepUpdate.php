<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;

final class StepUpdate
{
	public function __construct(
		public readonly Step $step,
		public readonly Progress $sectionProgress,
	)
	{
	}
}
