<?php

namespace Bitrix\Sign\Item\Member;

use Bitrix\Sign\Contract;
use Bitrix\Main\Type\DateTime;

class ReminderManual implements Contract\Item
{
	public function __construct(
		public ?DateTime $lastSendDate = null,
	)
	{
	}
}
