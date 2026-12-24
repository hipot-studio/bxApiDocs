<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

enum StubKind: string
{
	case NoAccess = 'no-access';
	case CannotOpen = 'cannot-open';
	case EditorUnavailable = 'editor-unavailable';
	case Outage = 'outage';
	case DocumentFull = 'document-full';
}
