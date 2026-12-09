<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Debugger;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\Contract\Arrayable;


final class Metrics implements Arrayable
{
	/**
	 * @var list<array<array-key, mixed>>
	 */
	private array $buffer = [];

	public static function fromArray(array $rows): self
	{
		if (!array_is_list($rows))
		{
			throw new ArgumentException('Metrics must be a list of entries.', 'rows');
		}

		foreach ($rows as $row)
		{
			$timestamp = is_array($row) ? ($row['timestamp'] ?? null) : null;
			if (
				!is_array($row)
				|| !isset($row['key'], $row['value'])
				|| !is_string($row['key'])
				|| !is_string($row['value'])
				|| (!is_int($timestamp) && (!is_float($timestamp) || !is_finite($timestamp)))
			)
			{
				throw new ArgumentException('Invalid metric entry.', 'rows');
			}
		}

		$metrics = new self();
		$metrics->buffer = $rows;

		return $metrics;
	}

	public function add(string $key, string $value, float $timestamp): void
	{
		$this->buffer[] = [
			'key' => $key,
			'value' => $value,
			'timestamp' => $timestamp,
		];
	}

	/**
	 * @return list<array<array-key, mixed>>
	 */
	public function toArray(): array
	{
		return $this->buffer;
	}
}
