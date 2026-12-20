<?php

declare(strict_types=1);

namespace Bitrix\Call\DTO;

use Bitrix\Main\Type\DateTime;

/**
 * A participant of a call.
 * Other modules construct it too: a new field is appended as an optional parameter.
 */
final class CallUserDto
{
	/**
	 * @param string $state One of \Bitrix\Call\CallUser::STATE_*.
	 * @param ?DateTime $firstJoined Null for a user who has never joined the call.
	 */
	public function __construct(
		public readonly int $userId,
		public readonly string $state,
		public readonly ?DateTime $firstJoined,
		public readonly ?DateTime $lastSeen,
	)
	{
	}
}
