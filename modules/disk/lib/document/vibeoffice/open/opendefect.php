<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

enum OpenDefect: string
{
	case UnclassifiedRefusal = 'unclassified_refusal';
	case WaitFuse = 'wait_fuse';
	case DeferredRecord = 'deferred_record';
	case ReopenLoop = 'reopen_loop';
}
