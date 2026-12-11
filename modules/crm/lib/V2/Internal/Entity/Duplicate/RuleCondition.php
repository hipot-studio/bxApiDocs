<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

final class RuleCondition
{
	public function __construct(
		public readonly string $fieldId,
		public readonly MatchStrictness $strictness,
		public readonly bool $isOrJoined,
	)
	{
	}
}

