<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection;

enum SetupPath: string
{
	case Self = 'self';
	case Integrator = 'integrator';
}
