<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\Main\ArgumentException;

/**
 * One condition of a row rule ready to be applied to a column: the column takes one of the values.
 *
 * Type, case mode and collation belong to the column the condition is applied to. For a department condition
 * that column is the owner field: its values are the employees of the departments, and the departments themselves
 * are kept in nodeIds.
 */
final readonly class RlsCondition
{
	public const MODE_VALUE = 'value';
	public const MODE_DEPARTMENT = 'department';

	public const OP_IN = 'in';

	public const CASE_EXACT = 'exact';
	public const CASE_INSENSITIVE = 'insensitive';

	/** @var list<string> */
	public array $values;

	/** @var list<int> */
	public array $nodeIds;

	/**
	 * @param string $fieldCode Field of the rule.
	 * @param string $fieldType Type of the column the condition is applied to.
	 * @param string $compareMode One of MODE_*.
	 * @param string|null $ownerField Employee field of a department condition, null otherwise.
	 * @param string $op One of OP_*.
	 * @param string $case One of CASE_*.
	 * @param string|null $collation Collation of the column the condition is applied to.
	 * @param array $values Canonical values; employee ids for a department condition.
	 * @param array $nodeIds Departments of a department condition.
	 *
	 * @throws ArgumentException
	 */
	public function __construct(
		public string $fieldCode,
		public string $fieldType,
		public string $compareMode,
		public ?string $ownerField,
		public string $op,
		public string $case,
		public ?string $collation,
		array $values,
		array $nodeIds = [],
	)
	{
		$isDepartment = $compareMode === self::MODE_DEPARTMENT;
		if ($isDepartment && ($ownerField === null || $ownerField === ''))
		{
			throw new ArgumentException('A department condition needs an owner field', 'ownerField');
		}

		if (!$isDepartment && $nodeIds !== [])
		{
			throw new ArgumentException('Only a department condition has nodes', 'nodeIds');
		}

		$values = array_unique(array_map('strval', $values));
		sort($values, SORT_STRING);
		$this->values = $values;

		$nodeIds = array_unique(array_map('intval', $nodeIds));
		sort($nodeIds, SORT_NUMERIC);
		$this->nodeIds = $nodeIds;
	}

	public function getApplyFieldCode(): string
	{
		return $this->compareMode === self::MODE_DEPARTMENT ? $this->ownerField : $this->fieldCode;
	}

	public function isFalse(): bool
	{
		return $this->values === [];
	}
}
