<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Bizproc;

final class StatusChangedTrigger
{
	public const FIELD_STATUS = 'STATUS';
	public const FIELD_PREVIOUS_STATUS = 'PREVIOUS_STATUS';
	public const FIELD_INITIATOR_USER_ID = 'INITIATOR_USER_ID';
	public const FIELD_EVENT_DATE_TIME = 'EVENT_DATE_TIME';
}
