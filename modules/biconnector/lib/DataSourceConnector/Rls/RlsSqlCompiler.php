<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

use Bitrix\BIConnector\Access\Rls\RlsCondition;
use Bitrix\BIConnector\Access\Rls\RlsConditionCollection;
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

	private const SUPPORTED_TYPES = ['int', 'double', 'string', 'date', 'datetime'];
	private const DEFAULT_TYPE = 'string';
	private const MULTI_VALUED_KEYS = ['GROUP_KEY', 'GROUP_CONCAT', 'GROUP_COUNT'];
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

		$type = (string)($field['FIELD_TYPE_EX'] ?? $field['FIELD_TYPE'] ?? self::DEFAULT_TYPE);
		if ($type !== $atom->fieldType || !in_array($type, self::SUPPORTED_TYPES, true))
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		foreach (self::MULTI_VALUED_KEYS as $key)
		{
			if (isset($field[$key]))
			{
				throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
			}
		}

		if ($groupKeys !== [] && !in_array($field['FIELD_NAME'] ?? null, $groupKeys, true))
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		return $field;
	}

	/**
	 * @param RlsConditionCollection $predicate
	 * @param array $fields FIELDS of the live table description.
	 * @param list<string> $groupKeys GROUP of the table description.
	 *
	 * @return RlsCompiledCondition
	 *
	 * @throws RlsApplyException
	 */
	public function compile(
		RlsConditionCollection $predicate,
		array $fields,
		array $groupKeys = [],
	): RlsCompiledCondition
	{
		$conjunctionsSql = [];
		$fieldCodes = [];
		foreach ($predicate->getConjunctions() as $conjunction)
		{
			$atomsSql = [];
			$conjunctionFieldCodes = [];
			$isFalse = false;
			foreach ($conjunction as $atom)
			{
				$field = self::matchField($atom, $fields, $groupKeys);
				$values = $this->formatValues($atom);
				if ($values === [])
				{
					$isFalse = true;

					continue;
				}

				$atomsSql[] = $this->formatAtom($atom, $field, $values);
				$conjunctionFieldCodes[] = $atom->getApplyFieldCode();
			}

			if ($isFalse || $atomsSql === [])
			{
				continue;
			}

			$conjunctionsSql[] = '(' . implode(' AND ', $atomsSql) . ')';
			array_push($fieldCodes, ...$conjunctionFieldCodes);
		}

		return new RlsCompiledCondition(
			match (count($conjunctionsSql))
			{
				0 => self::FALSE_SQL,
				1 => $conjunctionsSql[0],
				default => '(' . implode(' OR ', $conjunctionsSql) . ')',
			},
			array_values(array_unique($fieldCodes)),
		);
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
	 * @param list<string> $values SQL literals.
	 */
	private function formatAtom(RlsCondition $atom, array $field, array $values): string
	{
		$expression = $this->formatExpression($atom, $field);

		if ($this->dialect === RlsSqlDialect::Pgsql && count($values) >= self::PG_VALUES_THRESHOLD)
		{
			// Bare literals make a VALUES column text, which is not comparable with a date; one typed row types it.
			$cast = self::PG_VALUES_CASTS[$atom->fieldType] ?? null;
			if ($cast !== null)
			{
				$values[0] = "CAST({$values[0]} AS {$cast})";
			}

			return $expression . ' IN (VALUES (' . implode('),(', $values) . '))';
		}

		return $expression . ' IN (' . implode(',', $values) . ')';
	}

	private function formatExpression(RlsCondition $atom, array $field): string
	{
		$expression = (string)($field['FIELD_NAME'] ?? '');
		if (($field['IS_FIELD_NAME_PREPARED'] ?? 'Y') === 'N')
		{
			$expression = $this->sqlHelper->quote($expression);
		}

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
