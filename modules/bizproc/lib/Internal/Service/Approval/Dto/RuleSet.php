<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * A set of rules belonging to one employee, read and written whole.
 *
 * $assignedBy is filled for a set the employee did not write themselves: it is the head who handed it to
 * them, shown beside the set the subordinate may only read.
 */
final class RuleSet
{
	/** @param Rule[] $rules */
	public function __construct(
		public readonly ?int $id,
		public readonly int $ownerId,
		public readonly string $name,
		public readonly bool $isActive,
		public readonly array $rules = [],
		public readonly ?int $assignedBy = null,
	)
	{
	}
}
