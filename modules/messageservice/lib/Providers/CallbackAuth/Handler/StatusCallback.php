<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

use Bitrix\MessageService\DTO;
use Bitrix\MessageService\Message;

/**
 * Status callback of a provider that reports external states of already sent messages.
 *
 * The window check runs over the whole batch before the first write, so a single fresh message
 * refuses the entire legacy request.
 */
abstract class StatusCallback extends Base
{
	final protected function handle(): DTO\Response
	{
		$messages = [];
		foreach ($this->extractStatuses() as [$externalId, $externalStatus])
		{
			$messages[] = [
				Message::loadByExternalId($this->senderId, (string)$externalId),
				(string)$externalStatus,
			];
		}

		if ($messages === [])
		{
			// The window accepts only a proven pre-migration message, and an empty batch proves none.
			if ($this->isLegacyMode())
			{
				$this->guard()->assertPreMigration(null);
			}

			// An authenticated request without a single recognised status has nothing to confirm; the
			// answer repeats the one the previous script of the provider gave to such a request.
			return $this->emptyBatchResponse();
		}

		if ($this->isLegacyMode())
		{
			foreach ($messages as $index => [$message])
			{
				$this->guard()->assertPreMigration($message?->getDateInsert(), $index + 1);
			}
		}

		foreach ($messages as [$message, $externalStatus])
		{
			if ($message && $externalStatus !== '')
			{
				$message->updateStatusByExternalStatus($externalStatus);
			}
		}

		return $this->successResponse();
	}

	/**
	 * @return array<array{0: string, 1: string}>
	 */
	abstract protected function extractStatuses(): array;

	protected function successResponse(): DTO\Response
	{
		return $this->ok();
	}

	/**
	 * The answer to an authenticated request without a recognised status: the previous scripts
	 * answered it with an empty 200, never with the provider success code.
	 */
	protected function emptyBatchResponse(): DTO\Response
	{
		return $this->ok();
	}
}
