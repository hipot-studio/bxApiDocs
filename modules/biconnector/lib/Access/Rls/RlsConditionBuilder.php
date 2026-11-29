<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\BIConnector\DataSource\FieldKind;
use Bitrix\BIConnector\Internal\Services\RowRule\FieldDescriptor;
use Bitrix\BIConnector\Internal\Services\RowRule\RuleValueCanonizer;
use Bitrix\BIConnector\Internal\Services\RowRule\TokenDictionary;

/**
 * Builds the condition of one stored row rule for the viewer.
 *
 * A rule that no longer fits its field gives null, which the caller reads as a cell that lets no row through.
 * A rule that cannot be read at all is a failure of the whole table.
 */
final class RlsConditionBuilder
{
	private const DEPARTMENT_APPLY_TYPE = 'int';

	private readonly RuleValueCanonizer $canonizer;

	public function __construct(
		private readonly TokenExpander $expander,
		?RuleValueCanonizer $canonizer = null,
	)
	{
		$this->canonizer = $canonizer ?? new RuleValueCanonizer();
	}

	/**
	 * @param array $ruleRow Raw row with `ID`, `FIELD_NAME`, `VALUE_DATA`, of the table the condition is built for.
	 * @param FieldDescriptor|null $field Current description of the field of the rule.
	 * @param FieldDescriptor|null $ownerField Current description of the employee field of a department field.
	 * @param bool $keepSourceCase A free string is compared by the rules of the source, as the author typed it.
	 *
	 * @return RlsCondition|null Null when the rule no longer fits the field.
	 *
	 * @throws RlsException
	 */
	public function build(
		array $ruleRow,
		?FieldDescriptor $field,
		?FieldDescriptor $ownerField = null,
		bool $keepSourceCase = false,
	): ?RlsCondition
	{
		$items = $this->readItems($ruleRow['VALUE_DATA'] ?? null);

		if ($field === null || !$field->isSupported)
		{
			return null;
		}

		$tokens = [];
		$constants = [];
		foreach ($items as $item)
		{
			if ($item['k'] === RuleValueCanonizer::STORED_CONSTANT)
			{
				$canon = $this->canonizer->canonizeStoredConstant($field, $item['v']);
				if ($canon === null)
				{
					return null;
				}

				$constants[] = $canon;
			}
			elseif ($this->canonizer->isValueAcceptable($field, $item))
			{
				$tokens[] = $item['k'];
			}
			else
			{
				return null;
			}
		}

		return match ($field->kind)
		{
			FieldKind::DEPARTMENT => $this->buildDepartment($field, $ownerField, $tokens, $constants),
			FieldKind::EMPLOYEE => $this->buildValue($field, [...$constants, ...$this->expandEmployee($tokens)]),
			default => $this->buildValue($field, $constants, $keepSourceCase),
		};
	}

	/**
	 * @return list<array{k: string, v?: string}>
	 *
	 * @throws RlsException
	 */
	private function readItems(mixed $valueData): array
	{
		$items = is_string($valueData) ? json_decode($valueData, true) : null;
		if (!is_array($items) || $items === [] || !array_is_list($items))
		{
			throw new RlsException(RlsAccess::ERROR_RULE_UNREADABLE);
		}

		foreach ($items as $item)
		{
			$key = is_array($item) ? ($item['k'] ?? null) : null;
			if (!is_string($key))
			{
				throw new RlsException(RlsAccess::ERROR_RULE_UNREADABLE);
			}

			if ($key === RuleValueCanonizer::STORED_CONSTANT)
			{
				if (!is_string($item['v'] ?? null))
				{
					throw new RlsException(RlsAccess::ERROR_RULE_UNREADABLE);
				}
			}
			elseif (TokenDictionary::fromStored($key) === null)
			{
				throw new RlsException(RlsAccess::ERROR_TOKEN_UNKNOWN);
			}
		}

		return $items;
	}

	/**
	 * @param string[] $tokens Stored keys; only the viewer token is acceptable for an employee field.
	 *
	 * @return string[]
	 */
	private function expandEmployee(array $tokens): array
	{
		return $tokens === [] ? [] : [(string)$this->expander->getUserId()];
	}

	/**
	 * @param string[] $tokens
	 * @param string[] $constants
	 *
	 * @throws RlsException
	 */
	private function buildDepartment(
		FieldDescriptor $field,
		?FieldDescriptor $ownerField,
		array $tokens,
		array $constants,
	): RlsCondition
	{
		$expansion = $this->expander->expandDepartment($tokens, array_map('intval', $constants));

		return new RlsCondition(
			$field->code,
			self::DEPARTMENT_APPLY_TYPE,
			RlsCondition::MODE_DEPARTMENT,
			$field->ownerField,
			RlsCondition::OP_IN,
			RlsCondition::CASE_EXACT,
			$ownerField?->collation,
			array_map('strval', $expansion['userIds']),
			$expansion['nodeIds'],
		);
	}

	/**
	 * @param string[] $values
	 */
	private function buildValue(FieldDescriptor $field, array $values, bool $keepSourceCase = false): RlsCondition
	{
		$isFreeString = !$keepSourceCase && $field->kind === '' && $field->type === 'string';
		if ($isFreeString)
		{
			$values = array_map('mb_strtolower', $values);
		}

		return new RlsCondition(
			$field->code,
			$field->type,
			RlsCondition::MODE_VALUE,
			null,
			RlsCondition::OP_IN,
			$isFreeString ? RlsCondition::CASE_INSENSITIVE : RlsCondition::CASE_EXACT,
			$field->collation,
			$values,
		);
	}
}
