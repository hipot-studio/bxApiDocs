<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\DataSource\FieldKind;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsFieldSupport;

/**
 * Reads the fields of a table description for row rules.
 *
 * Type, kind and owner of a field are never stored in a rule: they come from the current description,
 * so a rule is checked against the table as it is now. Each table is read once per reader.
 */
final class FieldDescriptorReader
{
	private const KNOWN_KINDS = ['', FieldKind::EMPLOYEE, FieldKind::DEPARTMENT, FieldKind::DICTIONARY];
	private const NAME_FORMATS = [FieldKind::PERSON_FORMAT_NAME, FieldKind::PERSON_FORMAT_ID_NAME];

	private readonly TableDescriptionLoaderInterface $tableLoader;

	/** @var array<string, array{name: string, fields: array<string, FieldDescriptor>, hasUnions: bool}|null> */
	private array $tables = [];

	/**
	 * @param TableDescriptionLoaderInterface|null $tableLoader The catalog of BI Builder when null.
	 */
	public function __construct(?TableDescriptionLoaderInterface $tableLoader = null)
	{
		$this->tableLoader = $tableLoader ?? new CatalogTableDescriptionLoader();
	}

	public function hasTable(string $tableCode): bool
	{
		return $this->getTable($tableCode) !== null;
	}

	public function getTableName(string $tableCode): ?string
	{
		return $this->getTable($tableCode)['name'] ?? null;
	}

	/**
	 * @param string $tableCode
	 *
	 * @return FieldDescriptor[] In the order of the table description.
	 */
	public function getFields(string $tableCode): array
	{
		return array_values($this->getTable($tableCode)['fields'] ?? []);
	}

	public function getField(string $tableCode, string $fieldCode): ?FieldDescriptor
	{
		return $this->getTable($tableCode)['fields'][$fieldCode] ?? null;
	}

	/**
	 * Whether the table is built of several queries: its rows have no keys a single subquery can select.
	 */
	public function hasUnions(string $tableCode): bool
	{
		return $this->getTable($tableCode)['hasUnions'] ?? false;
	}

	/**
	 * @param string $tableCode
	 *
	 * @return array{name: string, fields: array<string, FieldDescriptor>, hasUnions: bool}|null
	 */
	private function getTable(string $tableCode): ?array
	{
		if (!array_key_exists($tableCode, $this->tables))
		{
			$this->tables[$tableCode] = $this->buildTable($this->tableLoader->load($tableCode));
		}

		return $this->tables[$tableCode];
	}

	private function buildTable(?array $rawTable): ?array
	{
		if ($rawTable === null)
		{
			return null;
		}

		$rawFields = is_array($rawTable['FIELDS'] ?? null) ? $rawTable['FIELDS'] : [];
		$groupKeys = is_array($rawTable['GROUP'] ?? null) ? $rawTable['GROUP'] : [];
		$fields = [];
		foreach ($rawFields as $code => $info)
		{
			$info = is_array($info) ? $info : [];
			$fields[(string)$code] = $this->buildField((string)$code, $info, $rawFields, $groupKeys);
		}

		return [
			'name' => (string)($rawTable['NAME'] ?? ''),
			'fields' => $fields,
			'hasUnions' => !empty($rawTable['UNIONS']),
		];
	}

	private function buildField(string $code, array $info, array $rawFields, array $groupKeys): FieldDescriptor
	{
		$type = RlsFieldSupport::getType($info);
		$kind = $info[FieldKind::KEY_KIND] ?? '';
		$kind = is_string($kind) ? $kind : null;
		$isNameColumn = $kind === FieldKind::EMPLOYEE
			&& $type === 'string'
			&& in_array($info[FieldKind::KEY_PERSON_FORMAT] ?? null, self::NAME_FORMATS, true)
		;
		if ($kind === FieldKind::EMPLOYEE && $type === 'string' && !$isNameColumn)
		{
			// a string that does not say how it spells the person is an ordinary string
			$kind = '';
		}
		$owner = $info[FieldKind::KEY_OWNER] ?? null;
		$owner = is_string($owner) && $owner !== '' ? $owner : null;
		$collation = $info['COLLATION'] ?? null;
		$collation = is_string($collation) && $collation !== '' ? $collation : null;

		$name = (string)($info['FIELD_DESCRIPTION'] ?? $code);
		if ($kind === FieldKind::EMPLOYEE && $type === 'int')
		{
			$name = self::findRoleName($info, $rawFields) ?? $name;
		}

		return new FieldDescriptor(
			$code,
			$name,
			$type,
			$kind ?? '',
			$owner,
			$kind !== null
				&& RlsFieldSupport::isApplicable($info, $groupKeys)
				&& $this->isSupported($type, $kind, $owner, $rawFields),
			$collation,
			RlsFieldSupport::isLinkKey($info, $groupKeys),
		);
	}

	/**
	 * An id column of an employee is named by the role of the person, as the column of the same person with the id
	 * and the name is: "Responsible", not "Responsible ID". The id column is found in the expression of that column,
	 * written by the concatenation of MySQL or of PostgreSQL. A name that still speaks of an ID is no role, the own name
	 * of the column stays then.
	 */
	private static function findRoleName(array $info, array $rawFields): ?string
	{
		$idExpression = self::normalizeExpression($info['FIELD_NAME'] ?? null);
		if ($idExpression === '')
		{
			return null;
		}

		$idsInBrackets = [
			"concat('[',{$idExpression},']')",
			"'['||{$idExpression}||']'",
		];
		foreach ($rawFields as $twin)
		{
			if (!is_array($twin) || ($twin[FieldKind::KEY_PERSON_FORMAT] ?? null) !== FieldKind::PERSON_FORMAT_ID_NAME)
			{
				continue;
			}

			$twinExpression = self::normalizeExpression($twin['FIELD_NAME'] ?? null);
			$isTwin = array_filter(
				$idsInBrackets,
				static fn(string $idInBrackets): bool => str_contains($twinExpression, $idInBrackets),
			);
			if (!$isTwin)
			{
				continue;
			}

			$name = trim((string)($twin['FIELD_DESCRIPTION'] ?? ''));

			return $name !== '' && !preg_match('/\bID\b/i', $name) ? $name : null;
		}

		return null;
	}

	private static function normalizeExpression(mixed $expression): string
	{
		return is_string($expression) ? mb_strtolower(preg_replace('/[\s`]+/', '', $expression)) : '';
	}

	private function isSupported(string $type, string $kind, ?string $owner, array $rawFields): bool
	{
		if (!in_array($kind, self::KNOWN_KINDS, true))
		{
			return false;
		}

		// A name of a person only shows the employee in a report: a rule restricts by the id column.
		if ($kind === FieldKind::EMPLOYEE)
		{
			return $type === 'int';
		}

		if ($kind === FieldKind::DEPARTMENT)
		{
			return $owner !== null && ($rawFields[$owner][FieldKind::KEY_KIND] ?? null) === FieldKind::EMPLOYEE;
		}

		return true;
	}
}
