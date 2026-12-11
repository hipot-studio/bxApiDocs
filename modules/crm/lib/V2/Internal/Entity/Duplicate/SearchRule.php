<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

use Bitrix\Main\ArgumentException;

final class SearchRule
{
	public const MAX_CONDITIONS = 10;

	/** @param RuleCondition[] $conditions */
	private function __construct(private readonly array $conditions)
	{
	}

	public static function fromArray(array $raw): self
	{
		$conditions = [];
		foreach (array_values($raw) as $index => $item)
		{
			$rawFieldId = $item['fieldId'] ?? '';
			if (!is_scalar($rawFieldId))
			{
				throw new ArgumentException('Rule condition fieldId must be a scalar value');
			}

			$fieldId = (string)$rawFieldId;
			if ($fieldId === '')
			{
				throw new ArgumentException('Rule condition must have fieldId');
			}

			$strictness = MatchStrictness::tryFrom((string)($item['strictness'] ?? ''));
			if ($strictness === null)
			{
				throw new ArgumentException('Unknown strictness for field ' . $fieldId);
			}

			$isOrJoined = $item['isOrJoined'] ?? false;
			$conditions[] = new RuleCondition(
				$fieldId,
				$strictness,
				$index > 0
					&& (is_scalar($isOrJoined) || $isOrJoined instanceof \Stringable)
					&& in_array(strtolower(trim((string)$isOrJoined, " \t\n\r\v")), ['1', 'true', 'on', 'yes'], true),
			);
		}

		if ($conditions === [])
		{
			throw new ArgumentException('Rule must have at least one condition');
		}

		return new self($conditions);
	}

	public static function fromJson(string $json): self
	{
		$raw = json_decode($json, true);

		return self::fromArray(is_array($raw) ? $raw : []);
	}

	public function toArray(): array
	{
		return array_map(
			static fn(RuleCondition $condition): array => [
				'fieldId' => $condition->fieldId,
				'strictness' => $condition->strictness->value,
				'isOrJoined' => $condition->isOrJoined,
			],
			$this->conditions,
		);
	}

	public function toJson(): string
	{
		return (string)json_encode($this->toArray(), JSON_UNESCAPED_UNICODE);
	}

	/** @return RuleCondition[] */
	public function getConditions(): array
	{
		return $this->conditions;
	}

	public function exceedsConditionLimit(): bool
	{
		return count($this->conditions) > self::MAX_CONDITIONS;
	}

	/** Whether any condition of the rule searches at the given strictness level, at any position. */
	public function hasStrictness(MatchStrictness $strictness): bool
	{
		foreach ($this->conditions as $condition)
		{
			if ($condition->strictness === $strictness)
			{
				return true;
			}
		}

		return false;
	}

	/** @return string[] */
	public function getFieldIds(): array
	{
		return array_values(array_unique(
			array_map(static fn(RuleCondition $c): string => $c->fieldId, $this->conditions),
		));
	}

	/** @return RuleCondition[][] */
	public function getGroups(): array
	{
		$groups = [];
		$current = [];
		foreach ($this->conditions as $condition)
		{
			if ($condition->isOrJoined && $current !== [])
			{
				$groups[] = $current;
				$current = [];
			}
			$current[] = $condition;
		}
		$groups[] = $current;

		return $groups;
	}

	/**
	 * @param string[] $availableFieldIds
	 * @return string[] fields the rule refers to but the entity type does not have
	 */
	public function findMissingFields(array $availableFieldIds): array
	{
		return array_values(array_diff($this->getFieldIds(), $availableFieldIds));
	}

	/** @param string[] $availableFieldIds */
	public function isApplicableTo(array $availableFieldIds): bool
	{
		return $this->findMissingFields($availableFieldIds) === [];
	}
}

