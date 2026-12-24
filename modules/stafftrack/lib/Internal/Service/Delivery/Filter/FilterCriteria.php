<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Filter;

use Bitrix\Main\Type\Date;

final class FilterCriteria
{
	/**
	 * @param array<string, list<string>> $lists
	 */
	private function __construct(
		public readonly ?string $query,
		public readonly ?Date $from,
		public readonly ?Date $to,
		private readonly array $lists,
		public readonly ?string $product,
		public readonly bool $unmarked,
	)
	{
	}

	/**
	 * @param array<mixed> $criteria
	 */
	public static function fromRequest(string $query, array $criteria): self
	{
		$from = self::readDate($criteria, FilterSpec::FIELD_VISIT_DATE . '_from');
		$to = self::readDate($criteria, FilterSpec::FIELD_VISIT_DATE . '_to');
		if ($from !== null && $to !== null && $from->format('Y-m-d') > $to->format('Y-m-d'))
		{
			throw new \InvalidArgumentException('The end of the visit date range precedes its start');
		}

		$lists = [];
		foreach (FilterSpec::LIST_FIELDS as $field)
		{
			$value = $criteria[$field] ?? [];
			$items = is_array($value) ? $value : [$value];
			$unique = [];
			foreach ($items as $item)
			{
				if (is_string($item) || is_int($item))
				{
					$item = trim((string)$item);
					if ($item !== '')
					{
						$unique[$item] = $item;
					}
				}
			}
			if ($unique !== [])
			{
				$lists[$field] = array_values($unique);
			}
		}

		$query = trim($query);
		$product = $criteria[FilterSpec::FIELD_PRODUCT] ?? '';
		$product = is_string($product) ? trim($product) : '';

		return new self(
			mb_strlen($query) >= 2 ? mb_strtolower($query) : null,
			$from,
			$to,
			$lists,
			$product === '' ? null : mb_strtolower($product),
			($criteria[FilterSpec::FIELD_UNMARKED] ?? null) === FilterSpec::UNMARKED_Y,
		);
	}

	public function isEmpty(): bool
	{
		return $this->query === null
			&& $this->from === null
			&& $this->to === null
			&& $this->lists === []
			&& $this->product === null
			&& !$this->unmarked;
	}

	/** @return list<string> */
	public function values(string $field): array
	{
		return $this->lists[$field] ?? [];
	}

	public function includesDate(Date $date): bool
	{
		$value = $date->format('Y-m-d');

		return ($this->from === null || $value >= $this->from->format('Y-m-d'))
			&& ($this->to === null || $value <= $this->to->format('Y-m-d'));
	}

	private static function readDate(array $criteria, string $field): ?Date
	{
		if (!array_key_exists($field, $criteria))
		{
			return null;
		}

		$value = $criteria[$field];
		if (
			!is_string($value)
			|| preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1
			|| !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
		)
		{
			throw new \InvalidArgumentException($field . ' must be a date in YYYY-MM-DD form');
		}

		return new Date($value, 'Y-m-d');
	}
}
