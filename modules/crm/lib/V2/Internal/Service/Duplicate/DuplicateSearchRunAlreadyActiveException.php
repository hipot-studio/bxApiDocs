<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

final class DuplicateSearchRunAlreadyActiveException extends \RuntimeException
{
	public function __construct()
	{
		parent::__construct('DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE');
	}
}
