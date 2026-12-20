<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\Exception;

use Bitrix\Main\SystemException;

/**
 * Raised by CallLogService::markAsSeen() when Sync did not take the marks of its calls. The old rows of the request
 * are marked and the counter is published by then: what fails is the answer, so that a client does not take it for
 * a success, read the list again, find the call of Sync still unseen and mark it again for as long as Sync fails.
 */
class SyncCallMarkFailedException extends SystemException
{
	public function __construct()
	{
		parent::__construct('Sync did not take the marks of its calls');
	}
}
