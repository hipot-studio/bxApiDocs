<?php

namespace Bitrix\BIConnector\Access\Permission;

use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupBindingTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupTable;
use Bitrix\BIConnector\Superset\MarketDashboardManager;
use Bitrix\BIConnector\Access\Rule\TableRule;
use Bitrix\BIConnector\Access\Rule\VariableRule;
use Bitrix\BIConnector\Access\Source\SourceAccessLevel;
use Bitrix\BIConnector\Access\Service\TableCatalogService;
use Bitrix\BIConnector\Access\Service\TableGroupMembershipService;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\Main\Access\Permission;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\UI\Public\Enum\IconSet\Outline;

final class PermissionDictionary extends Permission\PermissionDictionary
{
	public const VALUE_VARIATION_ALL = -1;

	public const BIC_ACCESS = 1;

	public const BIC_SETTINGS_ACCESS = 3;
	public const BIC_SETTINGS_EDIT_RIGHTS = 4;
	public const BIC_DASHBOARD_TAG_MODIFY = 5;


	public const BIC_EXTERNAL_DASHBOARD_CONFIG = 7;
	public const BIC_DELETE_ALL_UNUSED_ELEMENTS = 8;
	public const BIC_DASHBOARD_SHARE = 9;
	public const BIC_SETTINGS_EDIT_TABLE_RIGHTS = 10;
	public const BIC_SHARE_CONTROL = 11;

	public const BIC_SECTION_EDIT_DASHBOARD_RIGHTS = 12;
	public const BIC_EXTERNAL_DATA_ADD = 13;
	public const BIC_SETTINGS_EDIT_SOURCE_RIGHTS = 14;
	public const BIC_SETTINGS_EDIT_ROW_RULES = 15;

	public const BIC_DASHBOARD = 100;
	public const BIC_DASHBOARD_VIEW = 101;
	public const BIC_DASHBOARD_EDIT = 102;
	public const BIC_DASHBOARD_DELETE = 103;
	public const BIC_DASHBOARD_EXPORT = 104;
	public const BIC_DASHBOARD_COPY = 105;
	public const BIC_DASHBOARD_MODIFY_SETTINGS = 106;

	public const BIC_TABLE = 200;
	public const BIC_TABLE_VIEW = 201;
	public const BIC_TABLE_EDIT = 202;
	public const BIC_TABLE_EXPORT = 203;

	/** @var int deprecated */
	public const BIC_GROUP_MODIFY = 6;
	public const BIC_DASHBOARD_CREATE = 2;
	
	private static ?array $groupPermissions = null;

	private static ?array $tableGroupPermissions = null;

	private static ?array $tableGroupSubtitles = null;

	private static ?array $sourcePermissions = null;

	public static function getPermission($permissionId): array
	{
		if (is_string($permissionId) && self::isSourcePermission($permissionId))
		{
			return self::getSourcePermissions()[$permissionId] ?? self::buildSourcePermission($permissionId, '');
		}

		$groupPermission = is_string($permissionId) ? self::getGroupPermission($permissionId) : null;
		$permission = $groupPermission ?? parent::getPermission($permissionId);

		if ($permissionId === self::BIC_ACCESS)
		{
			$permission['title'] = Loc::getMessage('BIC_ACCESS_MSGVER_1');
			$permission['hint'] = Loc::getMessage('BIC_ACCESS_HINT_MSGVER_1');
		}

		if ($permissionId === self::BIC_DASHBOARD_EDIT)
		{
			$permission['title'] = Loc::getMessage('BIC_DASHBOARD_EDIT_MSGVER_1');
			$permission['hint'] = Loc::getMessage('HINT_BIC_DASHBOARD_EDIT_MSGVER_2');
		}

		if ($permissionId === self::BIC_DASHBOARD_EXPORT)
		{
			$permission['hint'] = Loc::getMessage('HINT_BIC_DASHBOARD_EXPORT_MSGVER_2');
		}

		if ($permissionId === self::BIC_DELETE_ALL_UNUSED_ELEMENTS)
		{
			$permission['title'] = Loc::getMessage('BIC_DELETE_ALL_UNUSED_ELEMENTS_MSGVER_2');
		}

		if ($permissionId === self::BIC_SETTINGS_EDIT_RIGHTS)
		{
			$permission['title'] = Loc::getMessage('BIC_SETTINGS_EDIT_RIGHTS_MSGVER_3');
		}

		if ($permission['type'] === Permission\PermissionDictionary::TYPE_TOGGLER)
		{
			$permission['minValue'] = '0';
			$permission['maxValue'] = '1';
		}
		elseif ($permission['type'] === Permission\PermissionDictionary::TYPE_DEPENDENT_VARIABLES)
		{
			$isTableGroup = is_string($permissionId) && self::isTableGroupPermission($permissionId);
			$permissionCodes = $isTableGroup ? self::getTablePermissionCodes() : self::getDashboardPermissionCodes();

			$permission['minValue'] = ['0'];
			$permission['maxValue'] = $permissionCodes;

			$separator = '|';
			$allSelectedKey = implode($separator, $permissionCodes);
			$permission['selectedVariablesAliases'] = [
				'separator' => $separator,
				$allSelectedKey => Loc::getMessage($isTableGroup ? 'BIC_TABLE_ACCESS_ALL' : 'BIC_DASHBOARD_ACCESS_ALL'),
			];
			$permission['dependentVariablesPopupHint'] = Loc::getMessage(
				$isTableGroup ? 'BIC_TABLE_GROUP_VARIABLES_HINT' : 'BIC_GROUP_VARIABLES_HINT'
			);
		}
		if (in_array($permissionId, self::getOldVariablesPermissions(), true))
		{
			$permission['type'] = Permission\PermissionDictionary::TYPE_MULTIVARIABLES;
		}

		return $permission;
	}

	public static function getDefaultPermissionValue($permissionId): int
	{
		$permission = self::getPermission($permissionId);
		if (
			$permission['type'] === self::TYPE_MULTIVARIABLES
			|| $permission['type'] === self::TYPE_DEPENDENT_VARIABLES
		)
		{
			return self::VALUE_VARIATION_ALL;
		}

		return self::VALUE_YES;
	}

	/**
	 * @return int[]
	 */
	public static function getDefaultPermissionGroupValues(): array
	{
		$groupPermissions = [
			self::BIC_DASHBOARD_VIEW,
			self::BIC_DASHBOARD_EDIT,
			self::BIC_DASHBOARD_DELETE,
			self::BIC_DASHBOARD_COPY,
		];

		if (MarketDashboardManager::getInstance()->isExportEnabled())
		{
			$groupPermissions[] = self::BIC_DASHBOARD_EXPORT;
		}

		return $groupPermissions;
	}

	private static function getOldVariablesPermissions(): array
	{
		return [
			self::BIC_DASHBOARD_VIEW,
			self::BIC_DASHBOARD_EDIT,
			self::BIC_DASHBOARD_COPY,
			self::BIC_DASHBOARD_DELETE,
			self::BIC_DASHBOARD_EXPORT,
		];
	}

	public static function getDashboardGroupPermissionId(int $groupId): string
	{
		return "G{$groupId}";
	}

	/**
	 * @param string $permission
	 *
	 * @return int Id of the group; 0 when the identifier is not a dashboard group.
	 */
	public static function getDashboardGroupIdFromPermission(string $permission): int
	{
		if (!self::isDashboardGroupPermission($permission))
		{
			return 0;
		}

		return (int)substr($permission, 1);
	}

	/**
	 * Only the identifier getDashboardGroupPermissionId() builds: a G anywhere else, a cell of a table among
	 * them, is no group. A placeholder of a new group is recognized by its own prefix.
	 *
	 * @param string $permission
	 *
	 * @return bool
	 */
	public static function isDashboardGroupPermission(string $permission): bool
	{
		return preg_match(self::getDashboardGroupPermissionPattern(), $permission) === 1;
	}

	/**
	 * The pattern lives in a method for the same reason as the pattern of the table groups.
	 *
	 * @return string
	 */
	private static function getDashboardGroupPermissionPattern(): string
	{
		return '/^G(0|[1-9]\d*)$/D';
	}

	public static function getTableGroupPermissionId(int $groupId): string
	{
		return "T{$groupId}";
	}

	/**
	 * The pattern lives in a method, not in a constant: the dictionary of the core builds its list of
	 * permissions by reflection over class constants, and a constant of any visibility lands in that list.
	 *
	 * @return string
	 */
	private static function getTableGroupPermissionPattern(): string
	{
		// (0|[1-9]\d*) and the D modifier keep the recognizer reversible: no leading zeros, no trailing line break
		return '/^T(0|[1-9]\d*)$/D';
	}

	public static function getTableGroupIdFromPermission(string $permission): int
	{
		if (preg_match(self::getTableGroupPermissionPattern(), $permission, $matches) !== 1)
		{
			return 0;
		}

		return (int)$matches[1];
	}

	public static function isTableGroupPermission(string $permission): bool
	{
		return preg_match(self::getTableGroupPermissionPattern(), $permission) === 1;
	}

	public static function getSourcePermissionId(int $sourceId): string
	{
		return "S{$sourceId}";
	}

	/**
	 * Kept in a method for the same reason as getTableGroupPermissionPattern(): a constant would land
	 * in the permission list the core builds by reflection.
	 *
	 * @return string
	 */
	public static function getSourcePermissionPattern(): string
	{
		// no leading zeros and the D modifier keep the recognizer reversible
		return '/^S([1-9]\d*)$/D';
	}

	public static function isSourcePermission(string $permissionId): bool
	{
		return preg_match(self::getSourcePermissionPattern(), $permissionId) === 1;
	}

	public static function getSourceIdFromPermission(string $permissionId): ?int
	{
		if (preg_match(self::getSourcePermissionPattern(), $permissionId, $matches) !== 1)
		{
			return null;
		}

		return (int)$matches[1];
	}

	/**
	 * Types of the sources that take no part in the source axis.
	 *
	 * @return string[]
	 */
	public static function getSourceTypesOutsideAxis(): array
	{
		return [
			Type::Csv->value,
			Type::System->value,
		];
	}

	/**
	 * Rows of the source axis ordered by the title of the source.
	 *
	 * The description carries no author: the list is read on every access check, where the caption is
	 * never looked at. PermissionConfig adds the caption for the matrix.
	 *
	 * @return array<string, array>
	 */
	public static function getSourcePermissions(): array
	{
		if (self::$sourcePermissions !== null)
		{
			return self::$sourcePermissions;
		}

		self::$sourcePermissions = [];
		$sources = ExternalSourceTable::getList([
			'select' => ['ID', 'TITLE'],
			'filter' => ['!@TYPE' => self::getSourceTypesOutsideAxis()],
			'order' => ['TITLE' => 'ASC', 'ID' => 'ASC'],
		]);
		while ($source = $sources->fetch())
		{
			$id = self::getSourcePermissionId((int)$source['ID']);
			self::$sourcePermissions[$id] = self::buildSourcePermission($id, (string)$source['TITLE']);
		}

		return self::$sourcePermissions;
	}

	private static function buildSourcePermission(string $permissionId, string $title): array
	{
		$separator = '|';
		$levels = [(string)SourceAccessLevel::Use->value, (string)SourceAccessLevel::Manage->value];

		// the same popup as the groups of reports and tables; the cell stores the highest level alone,
		// so the matrix gets it unfolded into the levels it includes, see PermissionConfig
		return [
			'id' => $permissionId,
			'title' => $title,
			'type' => self::TYPE_DEPENDENT_VARIABLES,
			'variables' => self::getSourcePermissionVariables(),
			'emptyValue' => 0,
			'minValue' => ['0'],
			'maxValue' => $levels,
			'selectedVariablesAliases' => [
				'separator' => $separator,
				implode($separator, $levels) => Loc::getMessage('BIC_SOURCE_ACCESS_MANAGE'),
			],
			'groupHead' => false,
			'hint' => '',
			'dependentVariablesPopupHint' => Loc::getMessage('BIC_SOURCE_VARIABLES_HINT'),
		];
	}

	private static function getSourcePermissionVariables(): array
	{
		$use = (string)SourceAccessLevel::Use->value;
		$manage = (string)SourceAccessLevel::Manage->value;

		return [
			[
				'id' => '0',
				'title' => Loc::getMessage('BIC_SOURCE_ACCESS_NONE'),
				'useAsNothingSelectedInSubsection' => true,
				'useAsEmpty' => true,
				'conflictsWith' => [$use, $manage],
			],
			[
				'id' => $use,
				'title' => Loc::getMessage('BIC_SOURCE_ACCESS_USE'),
				'hint' => Loc::getMessage('HINT_BIC_SOURCE_ACCESS_USE'),
			],
			[
				'id' => $manage,
				'title' => Loc::getMessage('BIC_SOURCE_ACCESS_MANAGE'),
				'hint' => Loc::getMessage('HINT_BIC_SOURCE_ACCESS_MANAGE'),
				'requires' => [$use],
			],
		];
	}

	public static function getTableCellPermissionId(string $tableCode): string
	{
		return self::getTableCellPermissionPrefix() . $tableCode;
	}

	/**
	 * @param string $permissionId
	 *
	 * @return string|null Code of the table; null when the identifier is not a cell of a role and a table.
	 */
	public static function getTableCodeFromCellPermission(string $permissionId): ?string
	{
		if (!self::isTableCellPermission($permissionId))
		{
			return null;
		}

		return substr($permissionId, strlen(self::getTableCellPermissionPrefix()));
	}

	/**
	 * The check is case-sensitive: the database compares identifiers without case, so the readers of the rows
	 * check every row again with this method.
	 *
	 * @param string $permissionId
	 *
	 * @return bool
	 */
	public static function isTableCellPermission(string $permissionId): bool
	{
		$prefix = self::getTableCellPermissionPrefix();

		return strlen($permissionId) > strlen($prefix) && str_starts_with($permissionId, $prefix);
	}

	/**
	 * Whether the database may take the identifier for a cell: it compares identifiers without case on MySQL.
	 * A right of the request that collides with a cell is dropped, or its deletion would reach the cell.
	 *
	 * @param string $permissionId
	 *
	 * @return bool
	 */
	public static function collidesWithTableCellPermission(string $permissionId): bool
	{
		$prefix = self::getTableCellPermissionPrefix();

		return strlen($permissionId) > strlen($prefix) && strncasecmp($permissionId, $prefix, strlen($prefix)) === 0;
	}

	/**
	 * The prefix lives in a method, not in a constant, for the same reason as the pattern of the table groups.
	 *
	 * @return string
	 */
	private static function getTableCellPermissionPrefix(): string
	{
		return 'TT';
	}

	public static function getTableRulePermissionId(string $tableCode): string
	{
		return self::getTableRulePermissionPrefix() . $tableCode;
	}

	/**
	 * @param string $permissionId
	 *
	 * @return string|null Code of the table; null when the identifier is not a link of a cell to a row rule.
	 */
	public static function getTableCodeFromRulePermission(string $permissionId): ?string
	{
		if (!self::isTableRulePermission($permissionId))
		{
			return null;
		}

		return substr($permissionId, strlen(self::getTableRulePermissionPrefix()));
	}

	/**
	 * A row that links the cell of a role and a table to a row rule, the id of the rule is its value.
	 * Case-sensitive for the same reason as isTableCellPermission().
	 *
	 * @param string $permissionId
	 *
	 * @return bool
	 */
	public static function isTableRulePermission(string $permissionId): bool
	{
		$prefix = self::getTableRulePermissionPrefix();

		return strlen($permissionId) > strlen($prefix) && str_starts_with($permissionId, $prefix);
	}

	/**
	 * Whether the database may take the identifier for a row of a cell, its right or its link to a row rule:
	 * it compares identifiers without case on MySQL. A right of the request that collides with them is dropped,
	 * or its deletion would reach the cell.
	 *
	 * @param string $permissionId
	 *
	 * @return bool
	 */
	public static function collidesWithTableCellOrRulePermission(string $permissionId): bool
	{
		$prefix = self::getTableRulePermissionPrefix();

		return self::collidesWithTableCellPermission($permissionId)
			|| (strlen($permissionId) > strlen($prefix) && strncasecmp($permissionId, $prefix, strlen($prefix)) === 0)
		;
	}

	private static function getTableRulePermissionPrefix(): string
	{
		return 'TR';
	}

	/**
	 * Value of a table row in the matrix that names a row rule of the cell, next to the values of the rights.
	 *
	 * @param int $ruleId
	 *
	 * @return string
	 */
	public static function getTableRuleValue(int $ruleId): string
	{
		return 'R' . $ruleId;
	}

	/**
	 * @param string $value
	 *
	 * @return int|null Id of the rule; null when the value names no rule.
	 */
	public static function getRuleIdFromTableValue(string $value): ?int
	{
		if (preg_match('/^R([1-9][0-9]*)$/D', $value, $matches) !== 1)
		{
			return null;
		}

		$ruleId = (int)$matches[1];

		// a number past the integer range turns into a float, and a cast of it names some other rule
		return (string)$ruleId === $matches[1] ? $ruleId : null;
	}

	/**
	 * Value of a table row that holds no rights of its own and follows the rights of its group.
	 * A method, not a constant, for the same reason as getTableGroupPermissionPattern().
	 *
	 * @return string
	 */
	public static function getTableInheritValue(): string
	{
		return '-1';
	}

	/**
	 * Id of the row of a table under the row of its group in the permission matrix.
	 * The matrix keys values by the id of a row, so a table in two groups gets two rows.
	 *
	 * @param int $groupId
	 * @param string $tableCode
	 *
	 * @return string
	 */
	public static function getTableRowPermissionId(int $groupId, string $tableCode): string
	{
		return "T{$groupId}:{$tableCode}";
	}

	/**
	 * @param string $permission
	 *
	 * @return array{groupId: int, tableCode: string}|null
	 */
	public static function parseTableRowPermissionId(string $permission): ?array
	{
		if (preg_match('/^T(0|[1-9]\d*):(.+)$/sD', $permission, $matches) !== 1)
		{
			return null;
		}

		$tableCode = $matches[2];
		// the code column of the table bindings holds 250 characters
		if (mb_strlen($tableCode) > 250)
		{
			return null;
		}

		return [
			'groupId' => (int)$matches[1],
			'tableCode' => $tableCode,
		];
	}

	public static function isTableRowPermission(string $permission): bool
	{
		return self::parseTableRowPermissionId($permission) !== null;
	}

	/**
	 * Row of a table under the row of its group. An empty value means the table follows the group,
	 * a mass action of the role column brings the table back to that state.
	 *
	 * @param int $groupId
	 * @param string $tableCode
	 * @param string $title
	 * @param bool $isValueClickable The cell is edited by the popup of the module instead of the built-in one.
	 * @param array<string, string> $ruleTitles Texts of the row rules of the table by their values in the cells.
	 *
	 * @return array
	 */
	public static function getTableRowPermission(
		int $groupId,
		string $tableCode,
		string $title,
		bool $isValueClickable,
		array $ruleTitles = [],
	): array
	{
		$separator = '|';
		$permissionCodes = self::getTablePermissionCodes();
		$inheritValue = self::getTableInheritValue();

		$variables = [
			[
				'id' => $inheritValue,
				'title' => Loc::getMessage('BIC_TABLE_INHERIT'),
				'isUseGroupHeadValuesInHint' => true,
				'secondary' => true,
				'conflictsWith' => ['0', ...$permissionCodes],
			],
		];
		foreach (self::getTablePermissionVariables() as $variable)
		{
			unset($variable['useAsNothingSelectedInSubsection'], $variable['useAsEmpty']);
			if ($variable['id'] === '0')
			{
				$variable['conflictsWith'] = [$inheritValue, ...$permissionCodes];
			}

			$variables[] = $variable;
		}

		$permission = [
			'id' => self::getTableRowPermissionId($groupId, $tableCode),
			'type' => self::TYPE_DEPENDENT_VARIABLES,
			'title' => $title,
			'subtitle' => $tableCode,
			'group' => self::getTableGroupPermissionId($groupId),
			'groupHead' => false,
			'variables' => $variables,
			'emptyValue' => [$inheritValue],
			'nothingSelectedValue' => ['0'],
			'minValue' => ['0'],
			'maxValue' => $permissionCodes,
			'setEmptyOnSetMinMaxValueInColumn' => true,
			'selectedVariablesAliases' => [
				'separator' => $separator,
				implode($separator, $permissionCodes) => Loc::getMessage('BIC_TABLE_ACCESS_ALL'),
			],
			// the own rights of the table are the variables outside the preset, ui shows them as a tab of its own
			'presets' => [
				[
					'id' => $inheritValue,
					'title' => Loc::getMessage('BIC_TABLE_INHERIT'),
					'icon' => Outline::FOLDER->value,
					// ui renders the description as html
					'description' => htmlspecialcharsbx((string)Loc::getMessage('BIC_TABLE_INHERIT_DESCRIPTION')),
					'showGroupHeadItems' => true,
					'variableIds' => [$inheritValue],
				],
			],
			'isClickable' => false,
			'isDeletable' => false,
			'isValueClickable' => $isValueClickable,
		];

		// the rules of rows are edited in the popup of the clickable cell only, so only such a cell shows them
		if ($isValueClickable)
		{
			$permission['valueMarker'] = [
				// the rule values of the cell, as getTableRuleValue() makes them
				'pattern' => '^R[1-9]\\d*$',
				'icon' => Outline::FILTER->value,
				// the green of the sign of a rule in the popup of the table
				'color' => 'var(--ui-color-accent-main-success)',
				'title' => Loc::getMessage('BIC_TABLE_ROW_RULES_MARKER'),
				// the texts of the rules the cells of the table use, listed in the hint of the sign
				'valueTitles' => $ruleTitles,
			];
		}

		return $permission;
	}

	/**
	 * @deprecated the reset covers both axes, use clearGroupPermissions()
	 */
	public static function clearDashboardGroupPermissions(): void
	{
		self::clearGroupPermissions();
	}

	public static function clearGroupPermissions(): void
	{
		self::$groupPermissions = null;
		self::$tableGroupPermissions = null;
		self::$tableGroupSubtitles = null;
		self::$sourcePermissions = null;

		VariableRule::clearCache();
		TableRule::clearCache();
		TableGroupMembershipService::clearCache();
	}

	/**
	 * Return the description of a group permission of the axis the id belongs to, null for any other id.
	 * The axes are asked apart: an id belongs to one of them, and building the dictionary of the other
	 * one would cost a read of its groups on every hit that has nothing to do with that axis.
	 *
	 * @param string $permissionId
	 *
	 * @return array|null
	 */
	private static function getGroupPermission(string $permissionId): ?array
	{
		$groupPermissions = self::isTableGroupPermission($permissionId)
			? self::getTableGroupPermissions()
			: self::getDashboardGroupPermissions()
		;

		return !empty($groupPermissions[$permissionId]) ? $groupPermissions[$permissionId] : null;
	}

	public static function getDashboardGroupPermissions(): array
	{
		if (self::$groupPermissions !== null)
		{
			return self::$groupPermissions;
		}

		self::$groupPermissions = [];
		// No relations in the select: the list is read on every access check, and a join hydrates every dashboard
		// of every group. No cache either: the rights follow the groups on the very next hit.
		$groups = SupersetDashboardGroupTable::getList([
			'select' => ['ID', 'NAME', 'TYPE'],
		]);

		$variables = self::getDashboardPermissionVariables();
		$dashboardCountByGroup = self::getDashboardCountByGroup();

		while ($group = $groups->fetch())
		{
			$groupId = (int)$group['ID'];
			$id = self::getDashboardGroupPermissionId($groupId);
			$dashboardCount = $dashboardCountByGroup[$groupId] ?? 0;
			self::$groupPermissions[$id] = [
				'id' => $id,
				'title' => $group['NAME'],
				'type' => self::TYPE_DEPENDENT_VARIABLES,
				'variables' => $variables,
				'emptyValue' => 0,
				'groupHead' => false,
				'subtitle' => Loc::getMessagePlural(
					'BIC_DASHBOARD_GROUP_SUBTITLE',
					$dashboardCount,
					['#COUNT#' => $dashboardCount],
				),
				'iconClass' => self::getGroupIconClass($group['TYPE'] === SupersetDashboardGroupTable::GROUP_TYPE_SYSTEM),
				'isClickable' => true,
				'isDeletable' => $group['TYPE'] === SupersetDashboardGroupTable::GROUP_TYPE_CUSTOM,
			];
		}

		return self::$groupPermissions;
	}

	/**
	 * Number of dashboards in each group, counted by the database.
	 * A binding to a dashboard that no longer exists is not counted.
	 *
	 * @return array<int, int> Id of the group to the number of its dashboards; a group without them is absent.
	 */
	private static function getDashboardCountByGroup(): array
	{
		$rows = SupersetDashboardGroupBindingTable::getList([
			'select' => ['GROUP_ID', 'DASHBOARD_COUNT'],
			'filter' => ['!=DASHBOARD.ID' => null],
			'runtime' => [
				new ExpressionField('DASHBOARD_COUNT', 'COUNT(%s)', ['DASHBOARD.ID']),
			],
			'group' => ['GROUP_ID'],
		]);

		$result = [];
		while ($row = $rows->fetch())
		{
			$result[(int)$row['GROUP_ID']] = (int)$row['DASHBOARD_COUNT'];
		}

		return $result;
	}

	public static function getTableGroupPermissions(): array
	{
		if (self::$tableGroupPermissions !== null)
		{
			return self::$tableGroupPermissions;
		}

		self::$tableGroupPermissions = [];
		$groups = TableGroupTable::getList([
			'select' => ['ID', 'NAME', 'TYPE'],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
			'cache' => ['ttl' => 3600],
		]);

		$variables = self::getTablePermissionVariables();

		while ($group = $groups->fetchObject())
		{
			$id = self::getTableGroupPermissionId($group->getId());
			self::$tableGroupPermissions[$id] = [
				'id' => $id,
				'title' => $group->getName(),
				'type' => self::TYPE_DEPENDENT_VARIABLES,
				'variables' => $variables,
				'emptyValue' => 0,
				'groupHead' => false,
				'iconClass' => self::getGroupIconClass($group->isSystem()),
				'isClickable' => true,
				'isDeletable' => $group->isSystem() === false,
			];
		}

		return self::$tableGroupPermissions;
	}

	/**
	 * Captions of the table group rows: the number of tables each group holds.
	 *
	 * Only the tables that exist are counted, the way the grid of the table groups counts them: a binding
	 * may name a code the catalog of this portal does not publish.
	 *
	 * Asked apart from the permission list on purpose: the permission list is read on every access
	 * check, where the caption is never looked at, while counting the tables walks the composition of
	 * every group.
	 *
	 * @return array<string, string> Permission id of the group to its caption.
	 */
	public static function getTableGroupSubtitles(): array
	{
		if (self::$tableGroupSubtitles !== null)
		{
			return self::$tableGroupSubtitles;
		}

		$groupIds = [];
		foreach (array_keys(self::getTableGroupPermissions()) as $permissionId)
		{
			$groupIds[$permissionId] = self::getTableGroupIdFromPermission((string)$permissionId);
		}
		$existingCodes = TableCatalogService::getExistingTableCodes(
			TableGroupMembershipService::getTableCodesByGroupIds($groupIds),
		);

		self::$tableGroupSubtitles = [];
		foreach ($groupIds as $permissionId => $groupId)
		{
			$tableCount = 0;
			foreach (TableGroupMembershipService::getTableCodesByGroupId($groupId) as $tableCode)
			{
				if (isset($existingCodes[$tableCode]))
				{
					$tableCount++;
				}
			}

			self::$tableGroupSubtitles[$permissionId] = Loc::getMessagePlural(
				'BIC_TABLE_GROUP_SUBTITLE',
				$tableCount,
				['#COUNT#' => $tableCount],
			);
		}

		return self::$tableGroupSubtitles;
	}

	/**
	 * @return int[]
	 */
	public static function getTablePermissionCodes(): array
	{
		return [
			self::BIC_TABLE_VIEW,
			self::BIC_TABLE_EDIT,
			self::BIC_TABLE_EXPORT,
		];
	}

	private static function getTablePermissionVariables(): array
	{
		$permissionCodes = self::getTablePermissionCodes();

		$variables = [
			[
				'id' => '0',
				'title' => Loc::getMessage('BIC_TABLE_NO_ACCESS'),
				'useAsNothingSelectedInSubsection' => true,
				'useAsEmpty' => true,
				'conflictsWith' => $permissionCodes,
			],
		];

		foreach ($permissionCodes as $permissionCode)
		{
			$permission = self::getPermission($permissionCode);
			$variable = [
				'id' => $permissionCode,
				'title' => $permission['title'],
				'hint' => $permission['hint'],
			];
			if ($permissionCode !== self::BIC_TABLE_VIEW)
			{
				$variable['requires'] = [
					self::BIC_TABLE_VIEW,
				];
			}

			$variables[] = $variable;
		}

		return $variables;
	}

	public static function getDashboardPermissionCodes(): array
	{
		$permissionCodes = [
			self::BIC_DASHBOARD_VIEW,
			self::BIC_DASHBOARD_EDIT,
			self::BIC_DASHBOARD_COPY,
			self::BIC_DASHBOARD_DELETE,
		];
		if (MarketDashboardManager::getInstance()->isExportEnabled())
		{
			$permissionCodes[] = self::BIC_DASHBOARD_EXPORT;
		}

		return $permissionCodes;
	}

	private static function getDashboardPermissionVariables(): array
	{
		$permissionCodes = self::getDashboardPermissionCodes();

		$variables = [
			[
				'id' => '0',
				'title' => Loc::getMessage('BIC_DASHBOARD_NO_ACCESS'),
				'useAsNothingSelectedInSubsection' => true,
				'useAsEmpty' => true,
				'conflictsWith' => $permissionCodes,
			],
		];


		foreach ($permissionCodes as $permissionCode)
		{
			$permission = self::getPermission($permissionCode);
			$variable = [
				'id' => $permissionCode,
				'title' => $permission['title'],
				'hint' => $permission['hint'],
			];
			if ($permissionCode === self::BIC_DASHBOARD_EDIT || $permissionCode === self::BIC_DASHBOARD_COPY)
			{
				$variable['requires'] = [
					self::BIC_DASHBOARD_VIEW,
				];
			}
			if ($permissionCode === self::BIC_DASHBOARD_DELETE)
			{
				$variable['requires'] = [
					self::BIC_DASHBOARD_VIEW,
					self::BIC_DASHBOARD_EDIT,
				];
			}
			if (MarketDashboardManager::getInstance()->isExportEnabled())
			{
				if ($permissionCode === self::BIC_DASHBOARD_EXPORT)
				{
					$variable['requires'] = [
						self::BIC_DASHBOARD_VIEW,
						self::BIC_DASHBOARD_EDIT,
						self::BIC_DASHBOARD_DELETE,
					];
				}
			}
			$variables[] = $variable;
		}

		return $variables;
	}

	private static function getGroupIconClass(bool $isSystem): string
	{
		return $isSystem
			? 'ui-icon ui-icon-file-air-folder-24'
			: 'ui-icon ui-icon-file-air-folder-person'
		;
	}

	public static function getNewGroupPermissions(): array
	{
		$separator = '|';
		$allSelectedKey = implode($separator, self::getDashboardPermissionCodes());

		return [
			'id' => 'new_G0',
			'title' => Loc::getMessage('BIC_DASHBOARD_GROUP_TITLE'),
			'type' => self::TYPE_DEPENDENT_VARIABLES,
			'variables' => self::getDashboardPermissionVariables(),
			'subtitle' => Loc::getMessagePlural('BIC_DASHBOARD_GROUP_SUBTITLE', 0, ['#COUNT#' => 0]),
			'minValue' => ['0'],
			'maxValue' => self::getDashboardPermissionCodes(),
			'selectedVariablesAliases' => [
				'separator' => $separator,
				$allSelectedKey => Loc::getMessage('BIC_DASHBOARD_ACCESS_ALL'),
			],
			'emptyValue' => 0,
			'groupHead' => false,
			'iconClass' => self::getGroupIconClass(false),
			'isClickable' => true,
			'isDeletable' => true,
			'isNew' => true,
			'isModified' => true,
			'dependentVariablesPopupHint' => Loc::getMessage('BIC_GROUP_VARIABLES_HINT'),
		];
	}

	/**
	 * Placeholder row of a table group that does not exist yet: it lives in the matrix until it is
	 * saved, so its id carries the new_ prefix the strict T<id> recognizer never accepts.
	 *
	 * @return array
	 */
	public static function getNewTableGroupPermissions(): array
	{
		$separator = '|';
		$permissionCodes = self::getTablePermissionCodes();
		$allSelectedKey = implode($separator, $permissionCodes);

		return [
			'id' => 'new_T0',
			'title' => Loc::getMessage('BIC_TABLE_GROUP_TITLE'),
			'type' => self::TYPE_DEPENDENT_VARIABLES,
			'variables' => self::getTablePermissionVariables(),
			'subtitle' => Loc::getMessagePlural('BIC_TABLE_GROUP_SUBTITLE', 0, ['#COUNT#' => 0]),
			'minValue' => ['0'],
			'maxValue' => $permissionCodes,
			'selectedVariablesAliases' => [
				'separator' => $separator,
				$allSelectedKey => Loc::getMessage('BIC_TABLE_ACCESS_ALL'),
			],
			'emptyValue' => 0,
			'groupHead' => false,
			'iconClass' => self::getGroupIconClass(false),
			'isClickable' => true,
			'isDeletable' => true,
			'isNew' => true,
			'isModified' => true,
			'dependentVariablesPopupHint' => Loc::getMessage('BIC_TABLE_GROUP_VARIABLES_HINT'),
		];
	}
}
