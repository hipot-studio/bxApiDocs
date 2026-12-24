<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

use Bitrix\MessageService\DTO;

final class Twilio extends StatusCallback
{
	protected function extractStatuses(): array
	{
		$smsSid = $this->post['SmsSid'] ?? null;
		$status = $this->post['SmsStatus'] ?? null;

		// A Twilio message SID is exactly 34 alphanumeric characters, so the pattern is anchored:
		// a longer string can only be a forged or corrupted identifier. D keeps $ from passing a trailing newline.
		if (!is_string($smsSid) || !is_string($status) || preg_match('|^[A-Z0-9]{34}$|iD', $smsSid) !== 1)
		{
			return [];
		}

		return [[$smsSid, $status]];
	}

	protected function successResponse(): DTO\Response
	{
		return new DTO\Response([
			'statusCode' => 200,
			'body' => '',
		]);
	}
}
