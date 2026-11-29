<?php

declare(strict_types=1);

namespace Bitrix\Vote\Integration\Im\Autoclose;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

final class PollAutocloseMessage extends AbstractMessage
{
	/**
	 * @param int $deadline Unix time of the deadline the poll is expected to have.
	 * @param int $attempt Number of the attempt, starting from 1.
	 * @param int|null $expectedCycleVersion Lifecycle cycle the task belongs to; null for a task without one.
	 */
	public function __construct(
		public readonly int $voteId,
		public readonly int $messageId,
		public readonly int $deadline,
		public readonly int $attempt,
		public readonly ?int $expectedCycleVersion = null,
	)
	{
	}

	/**
	 * A task without a cycle keeps the payload of the four fields, as PollAutocloseService::schedule() has queued it.
	 */
	public function jsonSerialize(): mixed
	{
		$data = parent::jsonSerialize();
		if ($this->expectedCycleVersion === null)
		{
			unset($data['expectedCycleVersion']);
		}

		return $data;
	}
}
