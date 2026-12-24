<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * A node of the `When` condition of a declaration: a group of child nodes or a leaf over one input.
 */
final readonly class SettingCondition
{
	/**
	 * @param string $property The input key of a leaf; empty for a group.
	 * @param array $values Expected values of a leaf: `[Value]` for eq and contains, `Values` for in.
	 * @param self[] $children Child nodes of a group.
	 */
	private function __construct(
		public SettingConditionOperator $operator,
		public string $property = '',
		public array $values = [],
		public array $children = [],
	) {}

	/**
	 * Builds a condition node.
	 *
	 * @param array $when The node of the declaration.
	 * @param array<string, SettingInput> $inputs Declared inputs a leaf may read.
	 * @return self|null Null when the node or any of its children cannot be built.
	 */
	public static function fromArray(array $when, array $inputs): ?self
	{
		foreach ([SettingConditionOperator::All, SettingConditionOperator::Any] as $group)
		{
			if (array_key_exists($group->value, $when))
			{
				return self::fromGroup($group, $when[$group->value], $inputs);
			}
		}

		$property = $when['Property'] ?? null;
		$operator = is_string($when['Op'] ?? null) ? SettingConditionOperator::tryFrom($when['Op']) : null;
		if (!is_string($property) || !isset($inputs[$property]))
		{
			return null;
		}

		return match ($operator)
		{
			SettingConditionOperator::Selected => new self($operator, $property),
			SettingConditionOperator::Equals, SettingConditionOperator::Contains => array_key_exists('Value', $when)
				? new self($operator, $property, [$when['Value']])
				: null,
			SettingConditionOperator::In => is_array($when['Values'] ?? null)
				? new self($operator, $property, $when['Values'])
				: null,
			default => null,
		};
	}

	private static function fromGroup(SettingConditionOperator $operator, mixed $nodes, array $inputs): ?self
	{
		if (!is_array($nodes))
		{
			return null;
		}

		$children = [];
		foreach ($nodes as $node)
		{
			$child = is_array($node) ? self::fromArray($node, $inputs) : null;
			if ($child === null)
			{
				return null;
			}
			$children[] = $child;
		}

		return new self($operator, children: $children);
	}
}
