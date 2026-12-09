<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * One rule of a set: the outcome it gives, the logic over its groups of conditions and, optionally, the
 * document type it is limited to. An empty document type means the rule applies to any document.
 *
 * $logic is AND or OR, $outcome is APPROVE, REJECT or MANUAL; the closed lists are checked on the way in,
 * where the input of the employee arrives.
 */
final class Rule
{
	/** @param ConditionGroup[] $groups */
	public function __construct(
		public readonly ?int $id,
		public readonly int $sort,
		public readonly string $logic,
		public readonly string $outcome,
		public readonly ?string $documentType,
		public readonly array $groups = [],
	)
	{
	}
}
