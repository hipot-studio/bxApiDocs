<?php

namespace Bitrix\BIConnector\Access\Component;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Public\Command\TableCell\TableRights;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Turns the table rows of the saved matrix into the cells of the roles.
 *
 * A row of a table lives under each group of the table, while the cell is one for a role and a table:
 * the rows leave the rights of the role and become its `tableCells`, written by the save of the roles.
 * Values `R<id>` of a row are the rules of the cell: they become `tableRules` of the role
 * while the row rules are on; with them off the role gets no `tableRules`, so the stored links stay as they are.
 * A group drawn before the save has rows `new_T<N>:<code>`: they count only for a group the request declares.
 */
final class TableCellPayload
{
	public const ERROR_CONFLICT = 'BICONNECTOR_TABLE_CELL_CONFLICT';
	public const RULE_VALUE_PREFIX = 'R';
	// Parameter of the save: 'Y' when the slider was drawn with the row rules on and its cells hold them.
	public const PARAMETER_ROW_RULES_SHOWN = 'rowRulesShown';
	private const PLACEHOLDER_PATTERN = '/^new_T(0|[1-9]\d*)$/D';

	public function __construct(private readonly ?bool $isRowRulesOn = null)
	{
	}

	/**
	 * The links of the cells are written only by a slider that showed them: a slider drawn while the rules were off
	 * sends its cells without rules, and its save must not take the stored links away.
	 *
	 * @param array $parameters Parameters of the save request.
	 * @param bool|null $isRowRulesOn The row rules are on now; read from the feature when null.
	 */
	public static function forRequest(array $parameters, ?bool $isRowRulesOn = null): self
	{
		$isShown = ($parameters[self::PARAMETER_ROW_RULES_SHOWN] ?? null) === 'Y';

		return new self($isShown && ($isRowRulesOn ?? Feature::isRowRulesEnabled()));
	}

	public static function isRuleValue(string $value): bool
	{
		return preg_match('/^' . self::RULE_VALUE_PREFIX . '[1-9]\d*$/D', $value) === 1;
	}

	/**
	 * Placeholders of the groups the request declares: heads `new_T<N>` that carry the group to create.
	 *
	 * @param array $accessRights Rights of the save request.
	 *
	 * @return string[]
	 */
	public static function getDeclaredPlaceholders(array $accessRights): array
	{
		$placeholders = [];
		foreach ($accessRights as $accessRight)
		{
			$permissionId = is_array($accessRight) ? (string)($accessRight['id'] ?? '') : '';
			if (
				preg_match(self::PLACEHOLDER_PATTERN, $permissionId) === 1
				&& is_array($accessRight['additionalRightData']['group'] ?? null)
			)
			{
				$placeholders[] = $permissionId;
			}
		}

		return array_values(array_unique($placeholders));
	}

	/**
	 * @param array[] $userGroups Roles of the save request.
	 * @param string[] $declaredPlaceholders Placeholders of the groups the save creates, see getDeclaredPlaceholders().
	 *
	 * @return Result Data: ['userGroups' => array[]] - the roles without table rows, a role that had them
	 * carries `tableCells` - code of the table to TableRights, null for a table that follows its groups,
	 * and, while the row rules are on, `tableRules` - code of the table to the ids of its rules, ascending.
	 */
	public function extract(array $userGroups, array $declaredPlaceholders = []): Result
	{
		$result = new Result();
		$declaredPlaceholders = array_fill_keys(array_map('strval', $declaredPlaceholders), true);

		foreach ($userGroups as &$userGroup)
		{
			if (!is_array($userGroup))
			{
				continue;
			}

			// cells come only from the table rows the zoning of the save has let through, never from the request
			unset($userGroup['tableCells'], $userGroup['tableRules']);

			if (!isset($userGroup['accessRights']) || !is_array($userGroup['accessRights']))
			{
				continue;
			}

			$rowValues = [];
			$accessRights = [];
			foreach ($userGroup['accessRights'] as $accessRight)
			{
				$permissionId = (string)($accessRight['id'] ?? '');
				$parsed = PermissionDictionary::parseTableRowPermissionId($permissionId)
					?? self::parsePlaceholderRowId($permissionId)
				;
				if ($parsed === null)
				{
					$accessRights[] = $accessRight;

					continue;
				}

				if (isset($parsed['placeholder']) && !isset($declaredPlaceholders[$parsed['placeholder']]))
				{
					// the group was removed before the save, its rows were left behind by the screen
					continue;
				}

				$rowValues[$parsed['tableCode']][$permissionId][] = (string)($accessRight['value'] ?? '');
			}

			$userGroup['accessRights'] = $accessRights;
			if (empty($rowValues))
			{
				continue;
			}

			$tableCells = [];
			$tableRules = [];
			foreach ($rowValues as $tableCode => $rows)
			{
				$tableCode = (string)$tableCode;
				$values = $this->getAgreedValues($rows);
				$rights = false;
				$ruleIds = [];
				if ($values !== null)
				{
					[$rightValues, $ruleIds] = $this->splitRules($values);
					// rules alone are a cell that follows its groups
					$rights = ($rightValues === [] && $ruleIds !== []) ? null : $this->buildRights($rightValues);
				}

				if ($rights === false)
				{
					$result->addError($this->getConflictError($userGroup['id'] ?? null, $tableCode));

					continue;
				}

				$tableCells[$tableCode] = $rights;
				$tableRules[$tableCode] = $ruleIds;
			}

			$userGroup['tableCells'] = $tableCells;
			if ($this->isRowRulesOn ?? Feature::isRowRulesEnabled())
			{
				$userGroup['tableRules'] = $tableRules;
			}
		}
		unset($userGroup);

		if ($result->isSuccess())
		{
			$result->setData(['userGroups' => $userGroups]);
		}

		return $result;
	}

	/**
	 * Descriptions of the table rows leave the rights of the request: they are rows of the screen, not
	 * permissions, and the save tells dashboard groups by a letter a table code may carry.
	 *
	 * @param array $accessRights
	 *
	 * @return array
	 */
	public function dropTableRows(array $accessRights): array
	{
		return array_values(array_filter(
			$accessRights,
			static fn($accessRight): bool => !(
				is_array($accessRight)
				&& (
					PermissionDictionary::isTableRowPermission((string)($accessRight['id'] ?? ''))
					|| self::parsePlaceholderRowId((string)($accessRight['id'] ?? '')) !== null
				)
			),
		));
	}

	/**
	 * Row of a table under a group drawn before the save. Recognized here only: the stored rows are read by
	 * PermissionDictionary on every path, and a placeholder must not pass where a real group id is needed.
	 *
	 * @return array{placeholder: string, tableCode: string}|null
	 */
	private static function parsePlaceholderRowId(string $permissionId): ?array
	{
		if (preg_match('/^(new_T(?:0|[1-9]\d*)):(.+)$/sD', $permissionId, $matches) !== 1)
		{
			return null;
		}

		// the same bound as for the rows of a stored group: the code column of the bindings holds 250 characters
		if (mb_strlen($matches[2]) > 250)
		{
			return null;
		}

		return [
			'placeholder' => $matches[1],
			'tableCode' => $matches[2],
		];
	}

	/**
	 * @param array<string, string[]> $rows Id of a row of the table to its values.
	 *
	 * @return string[]|null Values every row of the table agrees on, null when they differ.
	 */
	private function getAgreedValues(array $rows): ?array
	{
		$agreed = null;
		foreach ($rows as $values)
		{
			$values = array_values(array_unique($values));
			sort($values, SORT_STRING);

			if ($agreed !== null && $agreed !== $values)
			{
				return null;
			}

			$agreed = $values;
		}

		return $agreed;
	}

	/**
	 * @param string[] $values Values of a table row.
	 *
	 * @return array{0: string[], 1: int[]} Values of the rights and ids of the rules, ascending.
	 */
	private function splitRules(array $values): array
	{
		$rightValues = [];
		$ruleIds = [];
		foreach ($values as $value)
		{
			$ruleId = self::isRuleValue($value) ? (int)substr($value, strlen(self::RULE_VALUE_PREFIX)) : 0;
			if ($ruleId > 0 && self::RULE_VALUE_PREFIX . $ruleId === $value)
			{
				$ruleIds[] = $ruleId;
			}
			else
			{
				// a malformed or too long rule id stays among the rights and makes no state there
				$rightValues[] = $value;
			}
		}

		if ($ruleIds !== [])
		{
			// an empty value is skipped only next to rules, without them it makes no state as before
			$rightValues = array_values(array_filter($rightValues, static fn(string $value): bool => $value !== ''));
		}

		$ruleIds = array_values(array_unique($ruleIds));
		sort($ruleIds);

		return [$rightValues, $ruleIds];
	}

	/**
	 * @param string[] $values
	 *
	 * @return TableRights|null|false null - the table follows its groups, false - the values make no state.
	 */
	private function buildRights(array $values): TableRights|null|false
	{
		$inheritValue = PermissionDictionary::getTableInheritValue();
		if (in_array($inheritValue, $values, true))
		{
			return count($values) === 1 ? null : false;
		}

		if (in_array('0', $values, true))
		{
			return count($values) === 1 ? new TableRights(false, false, false) : false;
		}

		$operations = array_map('strval', PermissionDictionary::getTablePermissionCodes());
		if (empty($values) || array_diff($values, $operations) !== [])
		{
			return false;
		}

		return new TableRights(
			in_array((string)PermissionDictionary::BIC_TABLE_VIEW, $values, true),
			in_array((string)PermissionDictionary::BIC_TABLE_EDIT, $values, true),
			in_array((string)PermissionDictionary::BIC_TABLE_EXPORT, $values, true),
		);
	}

	private function getConflictError(mixed $roleId, string $tableCode): UserFacingError
	{
		return new UserFacingError(
			// the screen shows the message as html, and the code comes from the request
			(string)Loc::getMessage(
				'BICONNECTOR_TABLE_CELL_PAYLOAD_CONFLICT',
				['#TABLE#' => htmlspecialcharsbx($tableCode)],
			),
			self::ERROR_CONFLICT,
			[
				'roleId' => $roleId,
				'tableCode' => $tableCode,
			],
		);
	}
}
