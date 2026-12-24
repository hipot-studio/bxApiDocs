<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

use Bitrix\BIConnector\Access\Rls\RlsCondition;
use Bitrix\BIConnector\Access\Rls\RlsConditionCollection;
use Bitrix\BIConnector\Access\Rls\RlsLinkCondition;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

/**
 * The condition on the rows written to the query journal in the shape of the filter of the client,
 * so that the record does not tell the rules apart from the filter the client sent.
 */
final class RlsLogFilter
{
	public const VALUES_LIMIT = 20;
	public const BYTES_LIMIT = 16384;

	private const ONE_C_EQUALS = 'EQUALS';
	private const ONE_C_IN_LIST = 'IN_LIST';

	/**
	 * Filter for the SQL and Rest connectors: one OR group of cells, each cell joins its atoms by AND.
	 * A cell with an atom without values passes no row and is left out, as the connectors leave it out of the query.
	 * A link condition is an item {link, field, parent} whose parent is the condition of the parent in this shape.
	 *
	 * @return list<array>
	 */
	public static function forBitrixFilter(RlsConditionCollection $predicate): array
	{
		$cells = [];
		foreach ($predicate->getConjunctions() as $conjunction)
		{
			if (self::hasFalseAtom($conjunction))
			{
				continue;
			}

			$cell = [];
			foreach ($conjunction as $atom)
			{
				if ($atom instanceof RlsLinkCondition)
				{
					$cell[] = [
						'link' => $atom->parentTableCode,
						'field' => $atom->fieldCode,
						'parent' => self::forBitrixFilter($atom->parent)[0],
					];

					continue;
				}

				$values = self::cutValues($atom->values);
				$isSingle = count($values) === 1;
				$key = ($isSingle ? '=' : '@') . $atom->getApplyFieldCode();
				$value = $isSingle ? $values[0] : $values;

				if (array_key_exists($key, $cell))
				{
					$cell[] = [$key => $value];
				}
				else
				{
					$cell[$key] = $value;
				}
			}

			if ($cell !== [])
			{
				$cells[] = $cell;
			}
		}

		$fittingCount = self::countFitting(
			$cells,
			static fn(array $items): array => array_merge(['LOGIC' => 'OR'], $items),
		);

		return [array_merge(['LOGIC' => 'OR'], self::cutTail($cells, $fittingCount))];
	}

	/**
	 * Filter for the 1C connector: a plain list of entries joined by AND, or an empty OR group when no row passes.
	 * A link condition is an item {link, field, parent}, as in forBitrixFilter(): the keys of the parent rows are
	 * what the viewer may see, and the journal is read by others.
	 *
	 * @return list<array>
	 *
	 * @throws ArgumentException
	 */
	public static function forOneCFilter(RlsConditionCollection $predicate): array
	{
		$conjunctions = $predicate->getConjunctions();
		if (count($conjunctions) > 1)
		{
			throw new ArgumentException('1C takes a single conjunction', 'predicate');
		}

		// Nothing passes: the source is not asked, and the record is the same empty group as for SQL and Rest.
		if (self::isOneCFalse($conjunctions))
		{
			return [['LOGIC' => 'OR']];
		}

		$entries = [];
		foreach ($conjunctions[0] ?? [] as $atom)
		{
			if ($atom instanceof RlsLinkCondition)
			{
				$entries[] = [
					'link' => $atom->parentTableCode,
					'field' => $atom->fieldCode,
					'parent' => self::forBitrixFilter($atom->parent)[0],
				];

				continue;
			}

			$values = self::cutValues($atom->values);
			$isSingle = count($values) === 1;
			$entries[] = [
				'COLUMN' => $atom->getApplyFieldCode(),
				'OPERATOR' => $isSingle ? self::ONE_C_EQUALS : self::ONE_C_IN_LIST,
				'VALUE' => $isSingle ? $values[0] : $values,
			];
		}

		$fittingCount = self::countFitting($entries, static fn(array $items): array => $items);

		return self::cutTail($entries, $fittingCount);
	}

	/**
	 * @param list<list<RlsCondition|RlsLinkCondition>> $conjunctions
	 */
	private static function isOneCFalse(array $conjunctions): bool
	{
		return $conjunctions === [] || $conjunctions[0] === [] || self::hasFalseAtom($conjunctions[0]);
	}

	/**
	 * @param list<RlsCondition|RlsLinkCondition> $conjunction
	 */
	private static function hasFalseAtom(array $conjunction): bool
	{
		foreach ($conjunction as $atom)
		{
			if ($atom instanceof RlsLinkCondition ? $atom->parent->isFalse() : $atom->isFalse())
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array $where Filter of the client as the connector applied it.
	 * @param list<array>|null $append Condition from forBitrixFilter() or forOneCFilter(), null without one.
	 */
	public static function encodeFilters(array $where, ?array $append): string
	{
		foreach ($append ?? [] as $item)
		{
			$where[] = $item;
		}

		return Json::encode($where, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @param list<string> $values
	 *
	 * @return list<string>
	 */
	private static function cutValues(array $values): array
	{
		$count = count($values);
		if ($count <= self::VALUES_LIMIT)
		{
			return $values;
		}

		$kept = array_slice($values, 0, self::VALUES_LIMIT);
		$kept[] = self::marker($count - self::VALUES_LIMIT);

		return $kept;
	}

	/**
	 * The largest number of leading items whose encoded group, with the marker of the rest, fits the limit.
	 *
	 * @param list<array> $items
	 * @param callable(list<mixed>): array $wrap
	 */
	private static function countFitting(array $items, callable $wrap): int
	{
		$total = count($items);
		if (self::encodedLength($wrap($items)) <= self::BYTES_LIMIT)
		{
			return $total;
		}

		$low = 0;
		$high = $total - 1;
		while ($low < $high)
		{
			$middle = intdiv($low + $high + 1, 2);
			if (self::encodedLength($wrap(self::cutTail($items, $middle))) <= self::BYTES_LIMIT)
			{
				$low = $middle;
			}
			else
			{
				$high = $middle - 1;
			}
		}

		return $low;
	}

	/**
	 * @param list<array> $items
	 *
	 * @return list<mixed>
	 */
	private static function cutTail(array $items, int $keptCount): array
	{
		$total = count($items);
		if ($keptCount >= $total)
		{
			return $items;
		}

		$kept = array_slice($items, 0, $keptCount);
		$kept[] = self::marker($total - $keptCount);

		return $kept;
	}

	private static function encodedLength(array $value): int
	{
		return strlen(Json::encode($value, JSON_UNESCAPED_UNICODE));
	}

	private static function marker(int $droppedCount): string
	{
		return "\u{2026}(+" . $droppedCount . ')';
	}
}
