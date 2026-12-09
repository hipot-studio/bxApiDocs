<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * The dependency of a list response field on another one (DTO-01): the parent field and the options
 * every value of the parent leaves the child. The map is checked against the options of both fields
 * when the node is saved, and against the answer when the task is completed.
 */
final readonly class ResponseFieldDependency implements Arrayable
{
	public function __construct(
		public string $fieldId,
		/** @var array<string, list<string>> */
		public array $map = [],
	) {}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$fieldId = $raw['FieldId'] ?? null;
		$rawMap = $raw['Map'] ?? [];

		if (!is_string($fieldId) || $fieldId === '' || !is_array($rawMap))
		{
			return null;
		}

		$map = [];
		foreach ($rawMap as $parentOptionId => $optionIds)
		{
			// a json object gives the keys back as strings, a numeric one comes back as an int
			$parentOptionId = (string)$parentOptionId;
			if ($parentOptionId === '' || !is_array($optionIds))
			{
				return null;
			}

			$allowed = [];
			foreach ($optionIds as $optionId)
			{
				if (!is_string($optionId) || $optionId === '')
				{
					return null;
				}

				$allowed[] = $optionId;
			}

			$map[$parentOptionId] = $allowed;
		}

		return new self($fieldId, $map);
	}

	/**
	 * The options the child field is left with, given what the parent holds now. Several values of the
	 * parent give the union of their sets: two compatible choices must not leave the child empty.
	 *
	 * @param array $parentValues
	 * @return list<string>
	 */
	public function allowedOptionIds(array $parentValues): array
	{
		$allowed = [];
		foreach ($parentValues as $parentValue)
		{
			if (!is_scalar($parentValue))
			{
				continue;
			}

			foreach ($this->map[(string)$parentValue] ?? [] as $optionId)
			{
				if (!in_array($optionId, $allowed, true))
				{
					$allowed[] = $optionId;
				}
			}
		}

		return $allowed;
	}

	public function toArray(): array
	{
		return [
			'FieldId' => $this->fieldId,
			'Map' => $this->map,
		];
	}
}
