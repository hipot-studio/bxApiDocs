<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * An ordered group of conditions inside a rule. The group matches when its own logic holds over its
 * conditions, the rule matches when its logic holds over its groups.
 *
 * The group is stored as part of its rule and read back whole, so a condition the storage carries as
 * json becomes a {@see Condition} on the way in and json again on the way out.
 */
final class ConditionGroup
{
	/** @param Condition[] $conditions */
	public function __construct(
		public readonly int $sort,
		public readonly string $logic,
		public readonly array $conditions = [],
	)
	{
	}

	public static function fromArray(array $group): self
	{
		$conditions = [];
		foreach (is_array($group['conditions'] ?? null) ? $group['conditions'] : [] as $condition)
		{
			if (is_array($condition))
			{
				$conditions[] = Condition::fromArray($condition);
			}
		}

		return new self(
			sort: (int)($group['sort'] ?? 0),
			logic: (string)($group['logic'] ?? 'AND'),
			conditions: $conditions,
		);
	}

	public function toArray(): array
	{
		return [
			'sort' => $this->sort,
			'logic' => $this->logic,
			'conditions' => array_map(static fn(Condition $condition): array => $condition->toArray(), $this->conditions),
		];
	}
}
