<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

enum ConversionAction: string
{
	case Created = 'created';
	case Linked = 'linked';
}
