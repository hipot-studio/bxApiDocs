<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

final class SmsAssistentBy extends StatusCallback
{
	protected function extractStatuses(): array
	{
		$statuses = [];
		foreach ($this->post as $smsId => $externalStatus)
		{
			if (!is_string($externalStatus) || $externalStatus === '')
			{
				continue;
			}

			$statuses[] = [(string)$smsId, $externalStatus];
		}

		return $statuses;
	}
}
