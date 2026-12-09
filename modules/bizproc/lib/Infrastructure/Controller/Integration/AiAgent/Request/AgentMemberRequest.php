<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Request;

use Bitrix\Main\Validation\Rule\PositiveNumber;

/**
 * The one person of the composition an action of the owner is about: the exclusion names a copy and a member.
 *
 * Both rules live on the properties and are checked by the validation service, not by an `if` inside the
 * action.
 */
class AgentMemberRequest
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $templateId,
		#[PositiveNumber]
		public readonly int $userId,
	)
	{
	}

	public static function fromRequest(mixed $templateId, mixed $userId): self
	{
		return new self(self::toId($templateId), self::toId($userId));
	}

	/**
	 * A value that is no id at all becomes a zero and is refused by the rule of the property: the action
	 * never sees a parameter the server read differently from the one the client sent.
	 */
	private static function toId(mixed $value): int
	{
		if (is_bool($value) || !is_scalar($value))
		{
			return 0;
		}

		$id = filter_var($value, FILTER_VALIDATE_INT);

		return $id === false ? 0 : (int)$id;
	}
}
