<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\Access\Rls\HrOrgStructureReader;
use Bitrix\BIConnector\Access\Rls\RlsException;
use Bitrix\BIConnector\DataSource\FieldKind;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Internal\Model\RowRuleTable;
use Bitrix\BIConnector\Internal\Repository\Mapper\RowRuleMapper;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;

/**
 * Checks the fields of a row rule and brings its values to the stored canon.
 *
 * Values are checked against the current table description: type, kind and owner of a field are never taken
 * from the request. A comparison key is built for each value, so duplicates are found the same way for a request
 * and for a stored rule.
 */
final class RuleValueCanonizer
{
	public const OPERATOR_EQUAL = 'equal';
	public const OPERATOR_IN = 'in';

	public const MAX_VALUES = 500;
	public const MAX_VALUE_DATA_BYTES = 48000;
	public const MAX_DESCRIPTION_LENGTH = 2000;

	public const STORED_CONSTANT = 'c';
	/** A department of an employee field, its own members only. */
	public const STORED_DEPARTMENT = 'd';
	/** A department of an employee field with its subtree. */
	public const STORED_DEPARTMENT_TREE = 'dt';
	public const STORED_OPERATOR_EQUALS = 'EQUALS';
	public const STORED_OPERATOR_IN_LIST = 'IN_LIST';

	private const ITEM_TOKEN = 'token';
	private const ITEM_CONSTANT = 'constant';
	private const ITEM_USER = 'user';
	private const ITEM_DEPARTMENT = 'department';

	private const REQUIRED_FIELDS = ['tableCode', 'fieldCode', 'values'];

	private readonly RowRuleMapper $mapper;
	private readonly HrOrgStructureReader $org;

	public function __construct(?RowRuleMapper $mapper = null, ?HrOrgStructureReader $org = null)
	{
		$this->mapper = $mapper ?? new RowRuleMapper();
		$this->org = $org ?? new HrOrgStructureReader();
	}

	/**
	 * Whether free strings of a table of this source are compared as written, by the rules of the source,
	 * so spellings that differ in case only are different values.
	 */
	public static function isSourceCaseKept(?Type $tableType): bool
	{
		return $tableType === Type::Rest || $tableType === Type::Source1C;
	}

	/**
	 * Whether a rule on a table of this source takes one value only: the source does not apply a condition
	 * by a list, so a rule of more values would open every row.
	 */
	public static function isSingleValueSource(?Type $tableType): bool
	{
		return $tableType === Type::Source1C;
	}

	/**
	 * @param array $fields `tableCode`, `fieldCode`, `values`, `description` of the API; `operator` is optional
	 *     and is checked against the values only when given.
	 * @param FieldDescriptorReader $reader
	 * @param bool $keepSourceCase See isSourceCaseKept.
	 * @param bool $isSingleValue See isSingleValueSource; items are counted after the canon, tokens as one item each.
	 *
	 * @return Result Data: `values` - canonical stored items, `keys` - their comparison keys,
	 *     `valueData` - the stored JSON, `description` - null when empty; or the first error of the contract.
	 */
	public function validate(
		array $fields,
		FieldDescriptorReader $reader,
		bool $keepSourceCase = false,
		bool $isSingleValue = false,
	): Result
	{
		$result = new Result();

		foreach (self::REQUIRED_FIELDS as $name)
		{
			if ($this->isMissing($name, $fields[$name] ?? null))
			{
				return $result->addError(RowRuleError::create(RowRuleError::REQUIRED, ['field' => $name]));
			}
		}

		$tableCode = (string)$fields['tableCode'];
		if (!$reader->hasTable($tableCode))
		{
			return $result->addError(RowRuleError::create(RowRuleError::TABLE_NOT_FOUND, ['field' => 'tableCode']));
		}

		$field = $reader->getField($tableCode, (string)$fields['fieldCode']);
		if ($field === null || !$field->isSupported)
		{
			return $result->addError(RowRuleError::create(RowRuleError::FIELD_NOT_FOUND, ['field' => 'fieldCode']));
		}

		$requestValues = array_values($fields['values']);
		$operator = $fields['operator'] ?? null;
		if (!$this->isMissing('operator', $operator) && !$this->isOperatorValid($operator, count($requestValues)))
		{
			return $result->addError(RowRuleError::create(RowRuleError::OPERATOR_INVALID, ['field' => 'operator']));
		}

		$itemsResult = $this->canonizeItems($field, $requestValues, $keepSourceCase);
		if (!$itemsResult->isSuccess())
		{
			return $result->addErrors($itemsResult->getErrors());
		}

		['values' => $values, 'keys' => $keys] = $itemsResult->getData();

		if ($isSingleValue && count($values) > 1)
		{
			return $result->addError(RowRuleError::create(RowRuleError::SINGLE_VALUE_ONLY, ['field' => 'values']));
		}

		$description = $fields['description'] ?? null;
		$description = is_scalar($description) && (string)$description !== '' ? (string)$description : null;
		if ($description !== null && !mb_check_encoding($description, 'UTF-8'))
		{
			return $result->addError(RowRuleError::create(RowRuleError::VALUE_INVALID, ['field' => 'description']));
		}

		if (count($values) > self::MAX_VALUES)
		{
			return $result->addError(RowRuleError::create(
				RowRuleError::TOO_MANY_VALUES,
				['field' => 'values', 'limit' => self::MAX_VALUES],
			));
		}

		$valueData = $this->mapper->encodeValues($values);
		if ($this->getStoredLength($valueData) > self::MAX_VALUE_DATA_BYTES)
		{
			return $result->addError(RowRuleError::create(
				RowRuleError::TOO_LARGE,
				['field' => 'values', 'limit' => self::MAX_VALUE_DATA_BYTES],
			));
		}

		if ($description !== null && mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH)
		{
			return $result->addError(RowRuleError::create(
				RowRuleError::DESCRIPTION_TOO_LONG,
				['field' => 'description', 'limit' => self::MAX_DESCRIPTION_LENGTH],
			));
		}

		return $result->setData([
			'values' => $values,
			'keys' => $keys,
			'valueData' => $valueData,
			'description' => $description,
		]);
	}

	/**
	 * Whether a stored item still fits the field as the table describes it now.
	 *
	 * @param FieldDescriptor $field
	 * @param array $storedItem `['k' => string, 'v' => ?string]`.
	 *
	 * @return bool
	 */
	public function isValueAcceptable(FieldDescriptor $field, array $storedItem): bool
	{
		$storedKey = $storedItem['k'] ?? null;
		if ($storedKey === self::STORED_CONSTANT)
		{
			$value = $storedItem['v'] ?? null;

			return is_string($value) && $this->canonizeConstant($field, $value) !== null;
		}

		if (self::isStoredDepartment($storedKey))
		{
			$value = $storedItem['v'] ?? null;

			return $field->kind === FieldKind::EMPLOYEE && is_string($value) && $this->canonizeNodeId($value) !== null;
		}

		$code = is_string($storedKey) ? TokenDictionary::fromStored($storedKey) : null;

		return $code !== null && in_array($code, TokenDictionary::getAllowed($field->kind), true);
	}

	/**
	 * Whether values of the field are compared regardless of case: a free string.
	 *
	 * @param bool $keepSourceCase See isSourceCaseKept.
	 */
	public static function isCaseInsensitive(FieldDescriptor $field, bool $keepSourceCase = false): bool
	{
		if ($keepSourceCase || $field->type !== 'string')
		{
			return false;
		}

		return $field->kind === '';
	}

	/**
	 * Whether a stored key names a department of an employee field.
	 */
	public static function isStoredDepartment(mixed $storedKey): bool
	{
		return $storedKey === self::STORED_DEPARTMENT || $storedKey === self::STORED_DEPARTMENT_TREE;
	}

	/**
	 * Canonical spelling of a stored constant by the current description of the field, so a value written under
	 * an earlier type reads the same as one written now.
	 *
	 * @return string|null Null when the value does not fit the field any more.
	 */
	public function canonizeStoredConstant(FieldDescriptor $field, string $value): ?string
	{
		return $this->canonizeConstant($field, $value);
	}

	/**
	 * Comparison keys of stored items, built by the current description of the field.
	 *
	 * @param FieldDescriptor $field
	 * @param array $storedValues
	 * @param bool $keepSourceCase See isSourceCaseKept.
	 *
	 * @return string[] Unique keys, sorted.
	 */
	public function getStoredKeys(FieldDescriptor $field, array $storedValues, bool $keepSourceCase = false): array
	{
		$keys = [];
		foreach ($storedValues as $item)
		{
			$storedKey = is_array($item) ? ($item['k'] ?? null) : null;
			if (!is_string($storedKey))
			{
				continue;
			}

			if ($storedKey === self::STORED_CONSTANT)
			{
				$value = (string)($item['v'] ?? '');
				$keys[] = $this->getConstantKey(
					$field,
					$this->canonizeConstant($field, $value) ?? $value,
					$keepSourceCase,
				);
			}
			elseif (self::isStoredDepartment($storedKey))
			{
				$value = (string)($item['v'] ?? '');
				$keys[] = strtoupper($storedKey) . ':' . ($this->canonizeNodeId($value) ?? $value);
			}
			else
			{
				$keys[] = TokenDictionary::fromStored($storedKey) ?? $storedKey;
			}
		}

		$keys = array_values(array_unique($keys));
		sort($keys, SORT_STRING);

		return $keys;
	}

	/**
	 * Bytes of the value data as the column receives them: the save modifiers of the field store every 4-byte
	 * character as ten bytes of `:hex:`.
	 */
	private function getStoredLength(string $valueData): int
	{
		return strlen((string)RowRuleTable::getEntity()->getField('VALUE_DATA')->modifyValueBeforeSave($valueData, []));
	}

	private function isMissing(string $name, mixed $value): bool
	{
		if ($name === 'values')
		{
			return !is_array($value) || $value === [];
		}

		return !is_scalar($value) || trim((string)$value) === '';
	}

	/**
	 * The operator follows the values: a rule of one value compares for equality, a rule of more values - by the list.
	 * The stored OPERATOR column is not read.
	 *
	 * @param array $values Stored values of the rule.
	 */
	public static function getOperatorOf(array $values): string
	{
		return count($values) === 1 ? self::OPERATOR_EQUAL : self::OPERATOR_IN;
	}

	/**
	 * The operator written to the OPERATOR column on save, by the same rule as getOperatorOf().
	 *
	 * @param array $values Canonical values of the rule.
	 */
	public static function getStoredOperatorOf(array $values): string
	{
		return count($values) === 1 ? self::STORED_OPERATOR_EQUALS : self::STORED_OPERATOR_IN_LIST;
	}

	private function isOperatorValid(mixed $operator, int $valueCount): bool
	{
		return match ($operator)
		{
			self::OPERATOR_EQUAL => $valueCount === 1,
			self::OPERATOR_IN => true,
			default => false,
		};
	}

	/**
	 * @param FieldDescriptor $field
	 * @param array $requestValues Items of the API: `{type: token, code}`, `{type: constant, value}`, and on an
	 *     employee field `{type: user, value}` and `{type: department, value, subtree}`.
	 * @param bool $keepSourceCase
	 *
	 * @return Result Data: `values` and `keys` without repeats, tokens first, then constants by key, then
	 *     departments by key.
	 */
	private function canonizeItems(FieldDescriptor $field, array $requestValues, bool $keepSourceCase): Result
	{
		$result = new Result();
		$allowedTokens = TokenDictionary::getAllowed($field->kind);
		$isEmployee = $field->kind === FieldKind::EMPLOYEE;
		$tokenErrorIndex = null;
		$tokens = [];
		$constants = [];
		$departments = [];
		$userIds = [];
		$nodeIds = [];

		foreach ($requestValues as $index => $item)
		{
			$type = is_array($item) ? ($item['type'] ?? null) : null;
			if ($type === self::ITEM_CONSTANT)
			{
				$value = $item['value'] ?? null;
				$canon = is_string($value) || is_int($value)
					? $this->canonizeConstant($field, (string)$value)
					: null
				;
				if ($canon === null)
				{
					return $result->addError($this->createValueError(RowRuleError::VALUE_INVALID, $index));
				}

				$constants[$this->getConstantKey($field, $canon, $keepSourceCase)] ??= $canon;
			}
			elseif ($type === self::ITEM_TOKEN)
			{
				$code = $item['code'] ?? null;
				if (!is_string($code) || !in_array($code, $allowedTokens, true))
				{
					$tokenErrorIndex ??= $index;

					continue;
				}

				$tokens[$code] = TokenDictionary::toStored($code);
			}
			elseif ($type === self::ITEM_USER && $isEmployee)
			{
				$userId = $this->readPositiveId($item['value'] ?? null);
				if ($userId === null)
				{
					return $result->addError($this->createValueError(RowRuleError::VALUE_INVALID, $index));
				}

				$userIds[$index] = (int)$userId;
			}
			elseif ($type === self::ITEM_DEPARTMENT && $isEmployee)
			{
				$nodeId = $this->readPositiveId($item['value'] ?? null);
				$isSubtree = $this->readFlag($item['subtree'] ?? null);
				if ($nodeId === null || $isSubtree === null)
				{
					return $result->addError($this->createValueError(RowRuleError::VALUE_INVALID, $index));
				}

				$storedKey = $isSubtree ? self::STORED_DEPARTMENT_TREE : self::STORED_DEPARTMENT;
				$departments[strtoupper($storedKey) . ':' . $nodeId] ??= ['k' => $storedKey, 'v' => $nodeId];
				$nodeIds[$index] = (int)$nodeId;
			}
			else
			{
				return $result->addError($this->createValueError(RowRuleError::VALUE_INVALID, $index));
			}
		}

		$missingNodeIndex = $this->findMissingNodeIndex($nodeIds);
		if ($missingNodeIndex !== null)
		{
			return $result->addError($this->createValueError(RowRuleError::VALUE_INVALID, $missingNodeIndex));
		}

		if ($userIds !== [])
		{
			$usersResult = $this->canonizeUsers($field, $userIds, $keepSourceCase);
			if (!$usersResult->isSuccess())
			{
				return $result->addErrors($usersResult->getErrors());
			}

			$constants += $usersResult->getData()['constants'];
		}

		if ($tokenErrorIndex !== null)
		{
			return $result->addError($this->createValueError(RowRuleError::TOKEN_NOT_ALLOWED, $tokenErrorIndex));
		}

		uasort(
			$tokens,
			static fn(string $a, string $b): int => TokenDictionary::getOrder($a) <=> TokenDictionary::getOrder($b),
		);
		ksort($constants, SORT_STRING);
		ksort($departments, SORT_STRING);

		$values = [];
		foreach ($tokens as $storedKey)
		{
			$values[] = ['k' => $storedKey];
		}
		foreach ($constants as $canon)
		{
			$values[] = ['k' => self::STORED_CONSTANT, 'v' => $canon];
		}
		foreach ($departments as $department)
		{
			$values[] = $department;
		}

		return $result->setData([
			'values' => $values,
			'keys' => array_map(
				'strval',
				[...array_keys($tokens), ...array_keys($constants), ...array_keys($departments)],
			),
		]);
	}

	/**
	 * A picked user is stored as the id the employee column holds, once the user is found on the portal.
	 *
	 * @param FieldDescriptor $field An employee field.
	 * @param array<int, int> $userIds User id by the index of the item.
	 * @param bool $keepSourceCase
	 *
	 * @return Result Data: `constants` - canonical ids by comparison key; or an error of the first item
	 *     whose user is missing.
	 */
	private function canonizeUsers(FieldDescriptor $field, array $userIds, bool $keepSourceCase): Result
	{
		$result = new Result();
		$existing = [];
		$rows = UserTable::getList([
			'select' => ['ID'],
			'filter' => ['@ID' => array_values(array_unique($userIds))],
		]);
		while ($row = $rows->fetch())
		{
			$existing[(int)$row['ID']] = true;
		}

		$constants = [];
		foreach ($userIds as $index => $userId)
		{
			$canon = isset($existing[$userId]) ? $this->canonizeConstant($field, (string)$userId) : null;
			if ($canon === null)
			{
				return $result->addError($this->createValueError(RowRuleError::VALUE_INVALID, $index));
			}

			$constants[$this->getConstantKey($field, $canon, $keepSourceCase)] ??= $canon;
		}

		return $result->setData(['constants' => $constants]);
	}

	/**
	 * A picked department must be an active department of the structure, as a picked user must be on the portal.
	 * When the structure cannot be read, the rule is saved: a missing department opens no rows anyway.
	 *
	 * @param array<int, int> $nodeIds Department id by the index of the item.
	 *
	 * @return int|null The index of the first item whose department is missing.
	 */
	private function findMissingNodeIndex(array $nodeIds): ?int
	{
		if ($nodeIds === [])
		{
			return null;
		}

		try
		{
			$activeIds = array_flip($this->org->filterActiveDepartmentIds(array_values(array_unique($nodeIds))));
		}
		catch (RlsException)
		{
			return null;
		}

		foreach ($nodeIds as $index => $nodeId)
		{
			if (!isset($activeIds[$nodeId]))
			{
				return $index;
			}
		}

		return null;
	}

	private function readPositiveId(mixed $value): ?string
	{
		return is_string($value) || is_int($value) ? $this->canonizeNodeId((string)$value) : null;
	}

	/**
	 * A flag of the API as a JSON boolean or as the form encoding of AJAX spells it.
	 */
	private function readFlag(mixed $value): ?bool
	{
		return match ($value)
		{
			true, 'true', 'Y', '1', 1 => true,
			false, 'false', 'N', '0', 0 => false,
			default => null,
		};
	}

	private function createValueError(string $code, int $index): UserFacingError
	{
		return RowRuleError::create($code, ['field' => 'values', 'index' => $index]);
	}

	/**
	 * @return string|null The canonical spelling, or null when the value does not fit the field.
	 */
	private function canonizeConstant(FieldDescriptor $field, string $value): ?string
	{
		if (trim($value) === '' || !mb_check_encoding($value, 'UTF-8'))
		{
			return null;
		}

		if ($this->holdsPersonId($field))
		{
			$canon = preg_match('/^\d+$/D', $value) ? $this->trimLeadingZeros($value) : null;

			return $canon === '0' || !$this->fitsPhpInt($canon) ? null : $canon;
		}

		return match ($field->type)
		{
			'int' => $this->canonizeInt($value),
			'double' => $this->canonizeDouble($value),
			'date' => $this->isDateOfFormat($value, 'Y-m-d') ? $value : null,
			'datetime' => $this->isDateOfFormat($value, 'Y-m-d H:i:s') ? $value : null,
			default => $value,
		};
	}

	/**
	 * @return string|null The canonical id of a department node, or null when the value is not a positive integer.
	 */
	private function canonizeNodeId(string $value): ?string
	{
		$canon = preg_match('/^\d+$/D', $value) ? $this->trimLeadingZeros($value) : null;

		return $canon === '0' || !$this->fitsPhpInt($canon) ? null : $canon;
	}

	/**
	 * Employee and department columns take ids.
	 */
	private function holdsPersonId(FieldDescriptor $field): bool
	{
		return $field->kind === FieldKind::EMPLOYEE || $field->kind === FieldKind::DEPARTMENT;
	}

	private function canonizeInt(string $value): ?string
	{
		if (!preg_match('/^(-?)(\d+)$/D', $value, $matches))
		{
			return null;
		}

		$canon = $this->applySign($matches[1], $this->trimLeadingZeros($matches[2]));

		return $this->fitsPhpInt($canon) ? $canon : null;
	}

	/**
	 * Whether a canonical integer spelling stays within PHP_INT_MIN...PHP_INT_MAX: a cast of a wider number saturates,
	 * so its spelling no longer matches.
	 */
	private function fitsPhpInt(?string $canon): bool
	{
		return $canon !== null && (string)(int)$canon === $canon;
	}

	private function canonizeDouble(string $value): ?string
	{
		if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D', $value, $matches))
		{
			return null;
		}

		$number = $this->trimLeadingZeros($matches[2]);
		$fraction = rtrim($matches[3] ?? '', '0');
		if ($fraction !== '')
		{
			$number .= '.' . $fraction;
		}

		return $this->applySign($matches[1], $number);
	}

	private function trimLeadingZeros(string $digits): string
	{
		$trimmed = ltrim($digits, '0');

		return $trimmed === '' ? '0' : $trimmed;
	}

	private function applySign(string $sign, string $number): string
	{
		return $number === '0' ? $number : $sign . $number;
	}

	private function isDateOfFormat(string $value, string $format): bool
	{
		$date = \DateTimeImmutable::createFromFormat('!' . $format, $value);

		return $date !== false && $date->format($format) === $value;
	}

	private function getConstantKey(FieldDescriptor $field, string $canon, bool $keepSourceCase): string
	{
		return self::isCaseInsensitive($field, $keepSourceCase) ? mb_strtolower($canon) : $canon;
	}
}
