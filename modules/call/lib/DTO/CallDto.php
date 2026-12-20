<?php

declare(strict_types=1);

namespace Bitrix\Call\DTO;

use Bitrix\Main\Type\DateTime;

/**
 * A call with its participants.
 * Other modules construct it too: a new field is appended as an optional parameter.
 */
final class CallDto
{
	/**
	 * @param string $state One of \Bitrix\Call\Call::STATE_*.
	 * @param ?DateTime $startDate Null for a call whose start was never written.
	 * @param CallUserDto[] $users
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $chatId,
		public readonly string $state,
		public readonly int $initiatorId,
		public readonly ?DateTime $startDate,
		public readonly ?DateTime $endDate,
		public readonly array $users,
	)
	{
	}
}
