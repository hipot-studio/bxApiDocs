<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\History;

enum EventType: string
{
	case Message = 'message';
	case Error = 'error';
}
