<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

final class SmsEdnaru extends StatusCallback
{
	protected function extractStatuses(): array
	{
		$request = $this->decodeBody();

		if (isset($request['dlvStatus'], $request['imOutMessageId']))
		{
			// The old API branch reads smsOutMessageId while checking imOutMessageId; the known
			// mismatch is preserved so the branch keeps its current (empty) message id.
			return [[(string)($request['smsOutMessageId'] ?? ''), (string)$request['dlvStatus']]];
		}

		if (isset($request['requestId'], $request['status']))
		{
			return [[(string)$request['requestId'], (string)$request['status']]];
		}

		return [];
	}
}
