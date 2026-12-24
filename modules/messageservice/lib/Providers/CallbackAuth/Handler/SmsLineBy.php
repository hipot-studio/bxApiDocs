<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

final class SmsLineBy extends StatusCallback
{
	protected function extractStatuses(): array
	{
		$fields = $this->decodeBody();
		if (!isset($fields['id_message'], $fields['state']['state']))
		{
			return [];
		}

		return [[(string)$fields['id_message'], (string)$fields['state']['state']]];
	}
}
