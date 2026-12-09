<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule;

/**
 * Expression of a LOOP construction. Limit, interval and end date are kept as the client sent them: whether they
 * are acceptable is answered by the save-time validation, which has to see the raw value to refuse it.
 */
class LoopExpressionDto extends BaseExpressionDto
{
	/**
	 * @param array|null $activityData {Name, Type, ReturnProperties} of the loop activity.
	 * @param int|float|string|null $limit Null - no limit on repeats.
	 * @param array{value: string|null, unit: string|null}|null $interval
	 * @param string|null $endAt Date and time literal or an expression; null - no end date.
	 * @param list<ConstructionDto> $conditions Condition rows of the exit condition.
	 */
	public function __construct(
		public ?array $activityData,
		public int|float|string|null $limit,
		public ?array $interval,
		public ?string $endAt = null,
		public array $conditions = [],
	)
	{
	}

	/**
	 * @return list<ConstructionDto>
	 */
	public function getConditionConstructions(): array
	{
		return $this->conditions;
	}

	public static function fromArray(array $data): self
	{
		$conditions = [];
		foreach ($data['conditions'] ?? [] as $condition)
		{
			$construction = ConstructionDto::fromArray($condition);
			if (!$construction->constructionType->isCondition())
			{
				throw new \InvalidArgumentException(
					'Loop condition must be a condition construction: ' . $construction->constructionType->value,
				);
			}

			$conditions[] = $construction;
		}

		$limit = $data['limit'] ?? null;
		$endAt = $data['endAt'] ?? null;

		return new self(
			is_array($data['activityData'] ?? null) ? $data['activityData'] : null,
			is_scalar($limit) && !is_bool($limit) ? $limit : null,
			self::createDuration($data['interval'] ?? null),
			is_scalar($endAt) && !is_bool($endAt) ? (string)$endAt : null,
			$conditions,
		);
	}

	public function jsonSerialize(): array
	{
		return [
			'activityData' => $this->activityData,
			'limit' => $this->limit,
			'interval' => $this->interval,
			'endAt' => $this->endAt,
			'conditions' => array_map(
				static fn(ConstructionDto $condition) => [
					'id' => $condition->id,
					'type' => $condition->constructionType->value,
					'expression' => $condition->expression->jsonSerialize(),
				],
				$this->conditions,
			),
		];
	}

	private static function createDuration(mixed $data): ?array
	{
		if (!is_array($data))
		{
			return null;
		}

		$value = $data['value'] ?? null;
		$unit = $data['unit'] ?? null;

		return [
			'value' => is_scalar($value) && !is_bool($value) ? (string)$value : null,
			'unit' => is_string($unit) ? $unit : null,
		];
	}
}
