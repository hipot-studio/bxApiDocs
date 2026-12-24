<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

final class VisitActivityCompletionUnavailable extends \RuntimeException
{
	public function __construct()
	{
		parent::__construct('Update CRM to use this visit filter');
	}
}
