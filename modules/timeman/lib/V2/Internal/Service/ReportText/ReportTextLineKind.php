<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\ReportText;

enum ReportTextLineKind
{
	case Text;
	case Blank;
	// Markup without visible text, such as an attachment or an empty tag: not shown in the plain text
	case Invisible;
}
