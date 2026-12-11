<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

final class DiskCopyIntent
{
	private static array $stack = [];

	public static function run(DiskCopyPlan $plan, callable $save): mixed
	{
		self::register($plan);
		try
		{
			return $save();
		}
		finally
		{
			self::unregister($plan);
		}
	}

	public static function register(DiskCopyPlan $plan): void
	{
		self::$stack[] = $plan;
	}

	public static function unregister(DiskCopyPlan $plan): void
	{
		foreach (self::$stack as $index => $current)
		{
			if ($current === $plan)
			{
				unset(self::$stack[$index]);
				self::$stack = array_values(self::$stack);

				return;
			}
		}
	}

	/** @param list<string> $values */
	public static function authorize(
		int $entityTypeId,
		int $ufId,
		?int $itemId,
		int $userId,
		array $values,
	): ?DiskValueValidationResult
	{
		$copiedIds = self::trustedObjectIds($entityTypeId, $ufId, $itemId, $userId, $values);
		if ($copiedIds === null)
		{
			return null;
		}
		$ids = [];
		foreach ($values as $value)
		{
			foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
			{
				$ids[$id] = true;
			}
		}
		if (array_keys($ids) !== $copiedIds)
		{
			return null;
		}

		return DiskValueValidationResult::accepted(
			$values, [], $copiedIds, array_fill_keys($copiedIds, 'upload'),
		);
	}

	/** @param list<string> $values @return ?list<string> */
	public static function trustedObjectIds(
		int $entityTypeId,
		int $ufId,
		?int $itemId,
		int $userId,
		array $values,
	): ?array
	{
		foreach (array_reverse(self::$stack) as $plan)
		{
			if (
				$plan->entityTypeId !== $entityTypeId
				|| $plan->userId !== $userId
				|| $itemId !== null
				|| !isset($plan->fields[$ufId])
				|| $plan->fields[$ufId]['values'] !== $values
			)
			{
				continue;
			}
			return $plan->fields[$ufId]['objectIds'];
		}

		return null;
	}
}
