<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Request;

use Bitrix\Main\Validation\Rule\ElementsType;
use Bitrix\Main\Validation\Rule\Enum\Type;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\Max;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipService;
use Bitrix\Main\Validation\Rule\PositiveNumber;

/**
 * The people the owner lists in the composition of a launched copy.
 *
 * The rules live on the properties and are checked by the validation service, not by an `if` inside the
 * action: a non-positive copy and an empty selection are refused before any service of the feature is asked
 * anything. Whether the person may take part in a composition at all is a question of the employee and
 * belongs to the service.
 */
class AgentMembersRequest
{
	#[Max(MembershipService::MAX_BATCH_SIZE)]
	public readonly int $selectionSize;
	/**
	 * @param list<int> $userIds
	 */
	public function __construct(
		#[PositiveNumber]
		public readonly int $templateId,
		#[NotEmpty]
		#[ElementsType(Type::Integer)]
		public readonly array $userIds,
	)
	{
		$this->selectionSize = count($userIds);
	}

	public static function fromRequest(mixed $templateId, mixed $userIds): self
	{
		return new self(
			AgentTemplateRequest::fromRequest($templateId)->templateId,
			self::normalizeUserIds($userIds),
		);
	}

	/**
	 * The selector of the wizard hands the ids over as strings, so they arrive as the integers the rules are
	 * written for. A value that is no id at all becomes a zero instead of being dropped quietly: a selection
	 * the server read differently from the one the person made must not pass as a success, and the action
	 * refuses the zero as a person who takes no part in a composition.
	 *
	 * @return list<int>
	 */
	private static function normalizeUserIds(mixed $userIds): array
	{
		if (!is_array($userIds))
		{
			return [];
		}

		$ids = [];
		foreach ($userIds as $userId)
		{
			if (is_bool($userId) || !is_scalar($userId))
			{
				$ids[] = 0;

				continue;
			}

			$value = filter_var($userId, FILTER_VALIDATE_INT);
			$ids[] = $value === false ? 0 : (int)$value;
		}

		return array_values(array_unique($ids));
	}
}
