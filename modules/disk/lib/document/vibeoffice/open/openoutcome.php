<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

enum OpenOutcome: string
{
	case Ready = 'ready';
	case Wait = 'wait';
	case View = 'view';
	case Stub = 'stub';
}
