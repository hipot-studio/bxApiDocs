<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

final class ISmsCenter extends StatusCallback
{
	protected function extractStatuses(): array
	{
		$fields = $this->decodeBody();
		if (!isset($fields['message_id'], $fields['status']))
		{
			return [];
		}

		return [[(string)$fields['message_id'], (string)$fields['status']]];
	}
}
