<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

enum StepStatus: string
{
	case NotStarted = 'not_started';
	case Done = 'done';
}
