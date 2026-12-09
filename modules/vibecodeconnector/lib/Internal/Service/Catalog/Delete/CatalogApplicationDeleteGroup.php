<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

enum CatalogApplicationDeleteGroup: string
{
	case Complete = 'complete';
	case Partial = 'partial';
	case AlreadyDeleted = 'already_deleted';
	case AccessDenied = 'access_denied';
	case Temporary = 'temporary';
	case Unknown = 'unknown';
	case Failed = 'failed';
}
