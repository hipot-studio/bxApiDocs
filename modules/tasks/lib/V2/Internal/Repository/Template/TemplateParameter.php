<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Template;

enum TemplateParameter: int
{
	case RequireResult = 1;
	case ChecklistAutonumbering = 2;
}
