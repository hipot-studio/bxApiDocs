<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\Main\ArgumentException;

/**
 * Conditions on the rows of a table in disjunctive normal form: a row passes when it satisfies every condition
 * of at least one conjunction. An empty collection lets no row through; it never means "no restrictions".
 */
final class RlsConditionCollection
{
	/** @var list<list<RlsCondition>> */
	private readonly array $conjunctions;

	/**
	 * @param list<list<RlsCondition>> $conjunctions
	 * @param bool $isFlat A single list of conditions joined by AND, for consumers that cannot express OR.
	 *
	 * @throws ArgumentException
	 */
	public function __construct(array $conjunctions, private readonly bool $isFlat = false)
	{
		$normalized = [];
		foreach ($conjunctions as $conjunction)
		{
			$conditions = [];
			foreach ($conjunction as $condition)
			{
				if (!$condition instanceof RlsCondition)
				{
					throw new ArgumentException('A conjunction consists of row conditions', 'conjunctions');
				}

				$conditions[] = $condition;
			}

			$normalized[] = $conditions;
		}

		if ($isFlat && count($normalized) > 1)
		{
			throw new ArgumentException('A flat condition collection has at most one conjunction', 'conjunctions');
		}

		$this->conjunctions = $normalized;
	}

	public static function false(bool $isFlat = false): self
	{
		return new self([], $isFlat);
	}

	/**
	 * @return list<list<RlsCondition>>
	 */
	public function getConjunctions(): array
	{
		return $this->conjunctions;
	}

	public function isFalse(): bool
	{
		return $this->conjunctions === [];
	}

	public function isFlat(): bool
	{
		return $this->isFlat;
	}
}
