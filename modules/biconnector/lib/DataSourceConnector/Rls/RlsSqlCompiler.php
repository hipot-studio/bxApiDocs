<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

use Bitrix\BIConnector\Access\Rls\RlsCondition;
use Bitrix\BIConnector\Access\Rls\RlsConditionCollection;
use Bitrix\BIConnector\Access\Rls\RlsFingerprint;
use Bitrix\BIConnector\Access\Rls\RlsLinkCondition;
use Bitrix\Main\DB;

/**
 * Compiles the condition on the rows of a table into an SQL expression of one dialect.
 */
final class RlsSqlCompiler
{
	/**
	 * From this number of values an atom on PostgreSQL is a semi join on a VALUES list instead of a plain IN list.
	 *
	 * PostgreSQL 11 checks an IN list that is not an index condition value by value for every row,
	 * which makes a long list over LOWER() or a column without an index cost seconds.
	 */
	public const PG_VALUES_THRESHOLD = 10;

	private const PG_VALUES_CASTS = [
		'date' => 'date',
		'datetime' => 'timestamp',
	];

	private const FALSE_SQL = '1=0';
	private const KNOWN_COMPARE_MODES = [RlsCondition::MODE_VALUE, RlsCondition::MODE_DEPARTMENT];

	private readonly RlsSqlDialect $dialect;
	private readonly DB\SqlHelper $sqlHelper;
	private bool $isDatabaseCollationRead = false;
	private ?string $databaseCollationName = null;

	/**
	 * @param DB\Connection $connection Connection the condition is compiled for.
	 * @param bool $isDatabaseCollationTrusted Whether the collation of the database is the collation of a string
	 * column without a declared one; it is read from the connection on MySQL only and only when an atom needs it.
	 *
	 * @throws RlsApplyException
	 */
	public function __construct(
		private readonly DB\Connection $connection,
		private readonly bool $isDatabaseCollationTrusted = true,
	)
	{
		$dialect = RlsSqlDialect::fromConnection($connection);
		if ($dialect === null)
		{
			throw new RlsApplyException(RlsScope::REASON_DIALECT_UNSUPPORTED);
		}

		$this->dialect = $dialect;
		$this->sqlHelper = $connection->getSqlHelper();
	}

	/**
	 * The field of the description the atom is applied to, when the condition can be applied to it as it is now.
	 *
	 * @param RlsCondition $atom
	 * @param array $fields FIELDS of the table description.
	 * @param list<string> $groupKeys GROUP of the table description.
	 *
	 * @return array Description of the field.
	 *
	 * @throws RlsApplyException
	 */
	public static function matchField(RlsCondition $atom, array $fields, array $groupKeys = []): array
	{
		if (
			!in_array($atom->compareMode, self::KNOWN_COMPARE_MODES, true)
			|| $atom->op !== RlsCondition::OP_IN
		)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		$field = $fields[$atom->getApplyFieldCode()] ?? null;
		if (!is_array($field))
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		if (
			RlsFieldSupport::getType($field) !== $atom->fieldType
			|| !RlsFieldSupport::isApplicable($field, $groupKeys)
		)
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		return $field;
	}

	/**
	 * A condition with links reads the keys of the parent rows by subqueries in IN; it never brings a join,
	 * a derived table or EXISTS, so it stays an expression for any WHERE.
	 *
	 * @param RlsConditionCollection $predicate
	 * @param array $fields FIELDS of the live table description.
	 * @param list<string> $groupKeys GROUP of the table description.
	 * @param (\Closure(RlsLinkCondition): (RlsParentKeyQuery|RlsParentKeyList))|null $parentKeys Keys of a parent:
	 * a subquery on the connection of the child or a list read beforehand; without it a link condition is refused.
	 *
	 * @return RlsCompiledCondition
	 *
	 * @throws RlsApplyException
	 */
	public function compile(
		RlsConditionCollection $predicate,
		array $fields,
		array $groupKeys = [],
		?\Closure $parentKeys = null,
	): RlsCompiledCondition
	{
		$cells = [];
		foreach ($predicate->getConjunctions() as $conjunction)
		{
			$cell = $this->compileConjunction($conjunction, $fields, $groupKeys);
			if ($cell !== null)
			{
				$cells[] = $cell;
			}
		}

		$fieldCodes = [];
		$hasLinks = false;
		foreach ($cells as $cell)
		{
			array_push($fieldCodes, ...$cell['fieldCodes']);
			$hasLinks = $hasLinks || $cell['link'] !== null;
		}

		$maskFragments = [];
		$sql = $hasLinks
			? $this->buildLinkForm($cells, $fields, $groupKeys, $parentKeys, $maskFragments)
			: self::joinOwnCells($cells)
		;

		return new RlsCompiledCondition($sql, array_values(array_unique($fieldCodes)), $maskFragments);
	}

	/**
	 * The name of a field as an SQL expression.
	 */
	public function formatFieldName(array $field): string
	{
		$expression = (string)($field['FIELD_NAME'] ?? '');
		if (($field['IS_FIELD_NAME_PREPARED'] ?? 'Y') === 'N')
		{
			$expression = $this->sqlHelper->quote($expression);
		}

		return $expression;
	}

	/**
	 * @param list<array{own: list<string>, link: ?RlsLinkCondition}> $cells
	 */
	private static function joinOwnCells(array $cells): string
	{
		$conjunctionsSql = array_map(
			static fn(array $cell): string => '(' . implode(' AND ', $cell['own']) . ')',
			$cells,
		);

		return match (count($conjunctionsSql))
		{
			0 => self::FALSE_SQL,
			1 => $conjunctionsSql[0],
			default => '(' . implode(' OR ', $conjunctionsSql) . ')',
		};
	}

	/**
	 * The form of a condition with links, chosen by the equality of the canons of the link conditions only.
	 *
	 * @param list<array{own: list<string>, link: ?RlsLinkCondition}> $cells Conjunctions that pass some rows.
	 * @param list<string> $maskFragments Receives the fragments of the conditions of the parents.
	 *
	 * @throws RlsApplyException
	 */
	private function buildLinkForm(
		array $cells,
		array $fields,
		array $groupKeys,
		?\Closure $parentKeys,
		array &$maskFragments,
	): string
	{
		if ($parentKeys === null)
		{
			throw new RlsApplyException(RlsScope::REASON_CONNECTOR_UNSUPPORTED);
		}

		$groups = [];
		$hasOwnlessCell = false;
		$isEveryCellLinkOnly = true;
		foreach ($cells as $cell)
		{
			$groups[$cell['link'] === null ? '' : self::getLinkCanon($cell['link'])] = $cell['link'];
			$hasOwnlessCell = $hasOwnlessCell || $cell['own'] === [];
			$isEveryCellLinkOnly = $isEveryCellLinkOnly && $cell['own'] === [] && $cell['link'] !== null;
		}

		$queries = [];
		$inParent = function (RlsLinkCondition $link) use (
			$fields,
			$groupKeys,
			$parentKeys,
			&$queries,
			&$maskFragments,
		): string
		{
			$canon = self::getLinkCanon($link);
			if (!isset($queries[$canon]))
			{
				$query = $parentKeys($link);
				if ($query instanceof RlsParentKeyQuery)
				{
					$queries[$canon] = $this->formatLinkKey($link, $fields, $groupKeys) . ' IN (' . $query->sql . ')';
					array_push($maskFragments, $query->sql, ...$query->maskFragments);
				}
				elseif ($query instanceof RlsParentKeyList)
				{
					$queries[$canon] = $this->formatKeyList(
						$this->formatLinkKey($link, $fields, $groupKeys),
						$query,
						$maskFragments,
					);
					$maskFragments[] = $queries[$canon];
				}
				else
				{
					throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
				}
			}

			return $queries[$canon];
		};

		if (count($groups) === 1 && !isset($groups['']))
		{
			$inSql = $inParent($cells[0]['link']);
			if ($hasOwnlessCell)
			{
				return '(' . $inSql . ')';
			}

			return '(' . $inSql . ' AND ' . self::joinOwnCells($cells) . ')';
		}

		$merged = $isEveryCellLinkOnly ? RlsLinkCondition::merge(array_values($groups)) : null;
		if ($merged !== null)
		{
			return '(' . $inParent($merged) . ')';
		}

		// Cells with the same parent condition share one IN, in the place of the first of them.
		$slots = [];
		foreach ($cells as $cell)
		{
			$key = $cell['link'] === null ? count($slots) : self::getLinkCanon($cell['link']);
			$slots[$key][] = $cell;
		}

		$conjunctionsSql = [];
		foreach ($slots as $slotCells)
		{
			$link = $slotCells[0]['link'];
			if ($link === null)
			{
				$conjunctionsSql[] = '(' . implode(' AND ', $slotCells[0]['own']) . ')';

				continue;
			}

			$inSql = $inParent($link);
			$ownCells = array_values(array_filter($slotCells, static fn(array $cell): bool => $cell['own'] !== []));
			if (count($ownCells) < count($slotCells))
			{
				$conjunctionsSql[] = '(' . $inSql . ')';
			}
			elseif (count($ownCells) === 1)
			{
				$conjunctionsSql[] = '(' . implode(' AND ', [$inSql, ...$ownCells[0]['own']]) . ')';
			}
			else
			{
				$conjunctionsSql[] = '(' . $inSql . ' AND ' . self::joinOwnCells($ownCells) . ')';
			}
		}

		return '(' . implode(' OR ', $conjunctionsSql) . ')';
	}

	/**
	 * The link conditions whose keys the compilation reads, chosen as buildLinkForm() chooses them: one merged
	 * condition when every cell is a link only, else the conditions of the links of the cells, each once.
	 *
	 * A cell is told passing or not by the atoms only, without the checks of the values against the fields, so a
	 * cell the compilation drops may add a condition here; the compilation then reads what it needs itself.
	 *
	 * @return list<RlsLinkCondition>
	 */
	public static function getLinksToRead(RlsConditionCollection $predicate): array
	{
		$groups = [];
		$isEveryCellLinkOnly = true;
		foreach ($predicate->getConjunctions() as $conjunction)
		{
			$link = null;
			$hasOwn = false;
			$isFalse = false;
			foreach ($conjunction as $atom)
			{
				if ($atom instanceof RlsLinkCondition)
				{
					$link = $atom;
					$isFalse = $isFalse || $atom->parent->isFalse();
				}
				elseif ($atom->isFalse())
				{
					$isFalse = true;
				}
				else
				{
					$hasOwn = true;
				}
			}

			if ($isFalse || (!$hasOwn && $link === null))
			{
				continue;
			}

			$groups[$link === null ? '' : self::getLinkCanon($link)] = $link;
			$isEveryCellLinkOnly = $isEveryCellLinkOnly && !$hasOwn && $link !== null;
		}

		$links = array_values(array_filter($groups));
		if (count($groups) > 1 && $isEveryCellLinkOnly)
		{
			$merged = RlsLinkCondition::merge(array_values($groups));
			if ($merged !== null)
			{
				return [$merged];
			}
		}

		return $links;
	}

	private static function getLinkCanon(RlsLinkCondition $link): string
	{
		return RlsFingerprint::buildCanon(new RlsConditionCollection([[$link]]));
	}

	/**
	 * @throws RlsApplyException
	 */
	private function formatLinkKey(RlsLinkCondition $link, array $fields, array $groupKeys): string
	{
		$field = $fields[$link->fieldCode] ?? null;
		if (!is_array($field) || !RlsFieldSupport::isLinkKey($field, $groupKeys))
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		return $this->formatFieldName($field);
	}

	/**
	 * @param list<RlsCondition|RlsLinkCondition> $conjunction
	 *
	 * @return array{own: list<string>, link: ?RlsLinkCondition, fieldCodes: list<string>}|null Null when
	 * the conjunction passes no row.
	 *
	 * @throws RlsApplyException
	 */
	private function compileConjunction(array $conjunction, array $fields, array $groupKeys): ?array
	{
		$own = [];
		$link = null;
		$fieldCodes = [];
		$isFalse = false;
		foreach ($conjunction as $atom)
		{
			if ($atom instanceof RlsLinkCondition)
			{
				// A table has one link, so a conjunction holds one link condition at most.
				if ($link !== null)
				{
					throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
				}

				$link = $atom;
				$fieldCodes[] = $atom->fieldCode;
				$isFalse = $isFalse || $atom->parent->isFalse();

				continue;
			}

			$field = self::matchField($atom, $fields, $groupKeys);
			$values = $this->formatValues($atom);
			if ($values === [])
			{
				$isFalse = true;

				continue;
			}

			$own[] = $this->formatAtom($atom, $field, $values);
			$fieldCodes[] = $atom->getApplyFieldCode();
		}

		if ($isFalse || ($own === [] && $link === null))
		{
			return null;
		}

		return ['own' => $own, 'link' => $link, 'fieldCodes' => $fieldCodes];
	}

	/**
	 * @return list<string> SQL literals of the values.
	 *
	 * @throws RlsApplyException
	 */
	private function formatValues(RlsCondition $atom): array
	{
		$pattern = match ($atom->fieldType)
		{
			'int' => '/^-?\d+$/D',
			'double' => '/^-?\d+(\.\d+)?$/D',
			default => null,
		};

		if ($pattern === null)
		{
			return array_map(fn(string $value): string => $this->sqlHelper->convertToDbString($value), $atom->values);
		}

		foreach ($atom->values as $value)
		{
			if (!preg_match($pattern, $value))
			{
				throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
			}
		}

		return $atom->values;
	}

	/**
	 * The key of the child among the keys of the parent, printed as an atom on an integer field; no row passes
	 * an empty list.
	 *
	 * @param list<string> $maskFragments Receives each list of keys: an error text may quote a part of the condition.
	 *
	 * @throws RlsApplyException
	 */
	private function formatKeyList(string $expression, RlsParentKeyList $list, array &$maskFragments): string
	{
		if ($list->keys === [])
		{
			return self::FALSE_SQL;
		}

		foreach ($list->keys as $key)
		{
			if (!is_string($key) || !preg_match('/^-?\d+$/D', $key))
			{
				throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
			}
		}

		$keys = array_values($list->keys);
		if ($this->dialect !== RlsSqlDialect::Mysql)
		{
			return $this->formatInList($expression, $keys);
		}

		// A bare number would let MySQL cast a string key such as '156abc' to 156, and a string literal is compared
		// by the collation of a string column: a PAD SPACE one equals '156 ' to '156', a case-insensitive one may
		// equal other forms of digits. The first list keeps the index of the column; the second compares bytes,
		// whatever the collation, and is exact for an integer column as well.
		$keys = array_map(static fn(string $key): string => "'" . $key . "'", $keys);
		$indexed = $this->formatInList($expression, $keys);
		$exact = $this->formatInList('CAST(' . $expression . ' AS BINARY)', $keys);
		array_push($maskFragments, $indexed, $exact);

		return '(' . $indexed . ' AND ' . $exact . ')';
	}

	/**
	 * @param list<string> $values SQL literals.
	 */
	private function formatAtom(RlsCondition $atom, array $field, array $values): string
	{
		return $this->formatInList(
			$this->formatExpression($atom, $field),
			$values,
			self::PG_VALUES_CASTS[$atom->fieldType] ?? null,
		);
	}

	/**
	 * @param list<string> $values SQL literals.
	 * @param string|null $pgCast Type of the VALUES column on PostgreSQL, when bare literals would make it text.
	 */
	private function formatInList(string $expression, array $values, ?string $pgCast = null): string
	{
		if ($this->dialect === RlsSqlDialect::Pgsql && count($values) >= self::PG_VALUES_THRESHOLD)
		{
			// Bare literals make a VALUES column text, which is not comparable with a date; one typed row types it.
			if ($pgCast !== null)
			{
				$values[0] = "CAST({$values[0]} AS {$pgCast})";
			}

			return $expression . ' IN (VALUES (' . implode('),(', $values) . '))';
		}

		return $expression . ' IN (' . implode(',', $values) . ')';
	}

	private function formatExpression(RlsCondition $atom, array $field): string
	{
		$expression = $this->formatFieldName($field);

		if ($atom->case !== RlsCondition::CASE_INSENSITIVE)
		{
			return $expression;
		}

		return match ($this->dialect)
		{
			RlsSqlDialect::Mysql => $this->isCaseInsensitiveCollation($atom) ? $expression : "LOWER({$expression})",
			RlsSqlDialect::Pgsql => "LOWER({$expression})",
			RlsSqlDialect::Clickhouse => "lowerUTF8({$expression})",
		};
	}

	private function isCaseInsensitiveCollation(RlsCondition $atom): bool
	{
		$collation = $atom->collation ?? $this->getDatabaseCollation();

		return $collation !== null && str_ends_with(strtolower($collation), '_ci');
	}

	private function getDatabaseCollation(): ?string
	{
		if (!$this->isDatabaseCollationRead)
		{
			$this->isDatabaseCollationRead = true;
			$collation = $this->isDatabaseCollationTrusted ? $this->readDatabaseCollation() : null;
			$this->databaseCollationName = is_string($collation) && $collation !== '' ? $collation : null;
		}

		return $this->databaseCollationName;
	}

	private function readDatabaseCollation(): ?string
	{
		$row = $this->connection->query('SELECT @@collation_database AS COLLATION_NAME')->fetch();

		return is_array($row) ? ($row['COLLATION_NAME'] ?? null) : null;
	}
}
