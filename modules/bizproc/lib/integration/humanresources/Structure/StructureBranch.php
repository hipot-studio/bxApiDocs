<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * Branch of the company structure a node property points at. Plain strings on purpose: the enum is
 * the only structure vocabulary the activity layer sees.
 */
enum StructureBranch: string
{
	case Department = 'department';
	case Team = 'team';

	/**
	 * A branch from a raw activity property: a case, a string in any case with surrounding spaces,
	 * or a single-element array of such a string. Anything else is null.
	 */
	public static function tryFromProperty(mixed $value): ?self
	{
		if ($value instanceof self)
		{
			return $value;
		}

		if (is_array($value))
		{
			if (count($value) !== 1)
			{
				return null;
			}

			$value = reset($value);
		}

		if (!is_string($value))
		{
			return null;
		}

		return self::tryFrom(mb_strtolower(trim($value)));
	}

	/**
	 * The branches of a raw activity property in the order of the author: an array is read element by
	 * element, a scalar answers for a list of one and so a draft saved before the property went multiple
	 * keeps working. An empty slot is dropped, a branch named twice keeps its first place, and a slot no
	 * case answers for empties the whole list - the refusal a single unknown value gets.
	 *
	 * @return list<self>
	 */
	public static function tryListFromProperty(mixed $value): array
	{
		$slots = is_array($value) ? $value : [$value];

		$branches = [];
		foreach ($slots as $slot)
		{
			if ($slot === null || (is_string($slot) && trim($slot) === ''))
			{
				continue;
			}

			$branch = self::tryFromSlot($slot);
			if ($branch === null)
			{
				return [];
			}

			$branches[$branch->value] = $branch;
		}

		return array_values($branches);
	}

	/**
	 * One slot of the property: a case or a string in any case with surrounding spaces. No array is
	 * unwrapped here, unlike {@see self::tryFromProperty()}: a slot of a list is no list of its own.
	 */
	private static function tryFromSlot(mixed $value): ?self
	{
		if ($value instanceof self)
		{
			return $value;
		}

		return is_string($value) ? self::tryFrom(mb_strtolower(trim($value))) : null;
	}

	/**
	 * @return list<string>
	 */
	public static function values(): array
	{
		return array_map(static fn(self $branch): string => $branch->value, self::cases());
	}
}
