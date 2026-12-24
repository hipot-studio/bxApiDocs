<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

use Bitrix\MessageService\DTO;

final class SmsRu extends StatusCallback
{
	protected function extractStatuses(): array
	{
		$data = $this->post['data'] ?? null;
		if (!is_array($data))
		{
			return [];
		}

		$statuses = [];
		foreach ($data as $entry)
		{
			if (!is_string($entry))
			{
				continue;
			}

			$lines = explode("\n", $entry);
			if (count($lines) < 3 || $lines[0] !== 'sms_status')
			{
				continue;
			}

			$statuses[] = [(string)$lines[1], (string)$lines[2]];
		}

		return $statuses;
	}

	protected function successResponse(): DTO\Response
	{
		return new DTO\Response([
			'statusCode' => 200,
			'body' => '100',
		]);
	}

	/**
	 * The previous script answered an empty 200 only when data was missing or not an array; a data
	 * array without sms_status entries got the success code, otherwise SMS.RU repeats the request.
	 */
	protected function emptyBatchResponse(): DTO\Response
	{
		return is_array($this->post['data'] ?? null) ? $this->successResponse() : $this->ok();
	}
}
