<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

enum OpenFailureCode: string
{
	case InProgress = 'ERR-IN-PROGRESS';
	case SaveRefused = 'ERR-SAVE-REFUSED';
	case DocumentFull = 'ERR-DOC-FULL';
	case NoGrant = 'ERR-NO-GRANT';
	case FileTooLarge = 'ERR-FILE-TOO-LARGE';
	case FiletypeNotEditable = 'ERR-FILETYPE-NOT-EDITABLE';
	case UnsupportedFiletype = 'ERR-UNSUPPORTED-FILETYPE';
	case FiletypeMismatch = 'ERR-FILETYPE-MISMATCH';
	case Other413 = 'ERR-OPEN-413-OTHER';
	case Other422 = 'ERR-OPEN-422-OTHER';
	case PullFailed = 'ERR-PULL-FAILED';
	case PullTimeout = 'ERR-PULL-TIMEOUT';
	case NoCapacity = 'ERR-NO-CAPACITY';
	case CapacityFull = 'ERR-CAPACITY-FULL';
	case Auth = 'ERR-AUTH';
	case Suspended = 'ERR-VO-SUSPENDED';
	case OpenFailed = 'ERR-OPEN-FAILED';

	public const SOURCE_CHANGED = 'source_changed';


}
