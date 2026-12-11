<?php

namespace Bitrix\BIConnector\Access\Component\PermissionSection;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Component\PermissionConfig;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Service\TableCatalogService;
use Bitrix\BIConnector\Access\Service\TableGroupMembershipService;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleProvider;
use Bitrix\BIConnector\Public\Provider\TableCell\CellRuleProvider;
use Bitrix\Main\Application;

/**
 * Section of the table group rights: one row per group of tables, the rows of its tables under it.
 */
final class TableGroupSection extends BaseSection
{
	/**
	 * Prefix of a row whose group is not created yet.
	 */
	public const PLACEHOLDER_PREFIX = 'new_T';

	private readonly TableLinkRepository $linkRepository;

	/**
	 * @param RowRuleProvider|null $ruleProvider Reads the texts of the rules the cells use.
	 */
	public function __construct(
		private readonly ?RowRuleProvider $ruleProvider = null,
		?TableLinkRepository $linkRepository = null,
	)
	{
		$this->linkRepository = $linkRepository ?? new TableLinkRepository();
	}

	public function getCode(): string
	{
		return PermissionConfig::SECTION_TABLE_GROUP_RIGHTS;
	}

	public function canAddGroup(): bool
	{
		return true;
	}

	public function getRights(): array
	{
		$subtitles = PermissionDictionary::getTableGroupSubtitles();
		$tableTitles = null;
		$linkParents = null;
		$isValueClickable = Feature::isRowRulesEnabled();
		$isTableLinksEnabled = Feature::isTableLinksEnabled();
		$ruleTitles = null;

		$rights = [];
		foreach (array_keys(PermissionDictionary::getTableGroupPermissions()) as $permissionId)
		{
			$right = PermissionDictionary::getPermission($permissionId);
			// The caption costs a read of the whole table catalog, so it is asked for here: the
			// slider is the only reader that shows it.
			$right['subtitle'] = $subtitles[$permissionId] ?? '';

			$groupId = PermissionDictionary::getTableGroupIdFromPermission((string)$permissionId);
			$tableCodes = TableGroupMembershipService::getTableCodesByGroupId($groupId);
			if (empty($tableCodes))
			{
				$rights[] = $right;

				continue;
			}

			$tableTitles ??= TableCatalogService::getTableTitles();
			if ($isTableLinksEnabled)
			{
				$linkParents ??= $this->loadLinkParents();
				$tableCodes = self::placeChildrenUnderParents($tableCodes, $linkParents);
			}
			$ruleTitles ??= $isValueClickable ? $this->getUsedRuleTitles() : [];
			$right['groupHead'] = true;
			$rights[] = $right;
			array_push(
				$rights,
				...$this->getTableRows($groupId, $tableCodes, $tableTitles, $isValueClickable, $ruleTitles),
			);
		}

		return $rights;
	}

	/**
	 * The order the popup of the group shows the tables in: the order of the group, where a table whose parent
	 * is in the same group and is no child there itself follows that parent, after its elder siblings. One level
	 * only: a table under a child stays on the top level.
	 *
	 * @param string[] $tableCodes In the order of the group.
	 * @param array<string, string> $linkParents
	 *
	 * @return string[]
	 */
	private static function placeChildrenUnderParents(array $tableCodes, array $linkParents): array
	{
		$inGroup = array_fill_keys(array_map('strval', $tableCodes), true);
		$parentInGroup = static function (string $code) use ($inGroup, $linkParents): ?string {
			$parentCode = $linkParents[$code] ?? null;

			return $parentCode !== null && $parentCode !== $code && isset($inGroup[$parentCode]) ? $parentCode : null;
		};

		$children = [];
		$topCodes = [];
		foreach ($tableCodes as $code)
		{
			$code = (string)$code;
			$parentCode = $parentInGroup($code);
			if ($parentCode !== null && $parentInGroup($parentCode) === null)
			{
				$children[$parentCode][] = $code;
			}
			else
			{
				$topCodes[] = $code;
			}
		}

		$ordered = [];
		foreach ($topCodes as $code)
		{
			$ordered[] = $code;
			array_push($ordered, ...($children[$code] ?? []));
		}

		return $ordered;
	}

	/**
	 * @return array<string, string>
	 */
	private function loadLinkParents(): array
	{
		$parents = [];
		foreach ($this->linkRepository->findAll() as $link)
		{
			$parents[$link->getTableCode()] = $link->getParentTableCode();
		}

		return $parents;
	}

	/**
	 * The rows go in the order of placeChildrenUnderParents(): the slider shows that order and sorts nothing on
	 * top of it.
	 *
	 * @param int $groupId
	 * @param string[] $tableCodes
	 * @param array<string, string> $tableTitles
	 * @param bool $isValueClickable
	 * @param array<string, array<string, string>> $ruleTitles
	 *
	 * @return array[]
	 */
	private function getTableRows(
		int $groupId,
		array $tableCodes,
		array $tableTitles,
		bool $isValueClickable,
		array $ruleTitles,
	): array
	{
		$rows = [];
		foreach ($tableCodes as $tableCode)
		{
			$title = (string)($tableTitles[$tableCode] ?? $tableCode);
			$rows[] = PermissionDictionary::getTableRowPermission(
				$groupId,
				(string)$tableCode,
				$title,
				$isValueClickable,
				$ruleTitles[(string)$tableCode] ?? [],
			);
		}

		return $rows;
	}

	/**
	 * Texts of the row rules the cells of the roles use, by table: the sign of the rules of a cell lists them.
	 * Only the rules in use are read, without a check of access to each rule: the texts are given to a person who
	 * may edit the section, as the selector of rules does; a read-only section of the matrix would put them into
	 * the page otherwise. A failed read leaves without texts only the rules it failed on, the page of rights still opens.
	 *
	 * @return array<string, array<string, string>> `[tableCode => [cell value of the rule => text]]`
	 */
	private function getUsedRuleTitles(): array
	{
		if (!$this->canEdit())
		{
			return [];
		}

		try
		{
			$usedIds = [];
			foreach ((new CellRuleProvider())->getRuleIds() as $cells)
			{
				foreach ($cells as $tableCode => $ruleIds)
				{
					foreach ($ruleIds as $ruleId)
					{
						$usedIds[(int)$ruleId][(string)$tableCode] = true;
					}
				}
			}
		}
		catch (\Throwable $exception)
		{
			$this->logRuleTitlesError($exception);

			return [];
		}

		$provider = $this->ruleProvider ?? new RowRuleProvider();
		$titles = [];
		foreach (array_chunk(array_keys($usedIds), RowRuleProvider::MAX_LIMIT) as $ids)
		{
			try
			{
				$rules = $provider->getByIds($ids);
			}
			catch (\Throwable $exception)
			{
				$this->logRuleTitlesError($exception);

				continue;
			}

			foreach ($rules as $rule)
			{
				$tableCode = (string)($rule['tableCode'] ?? '');
				$ruleId = (int)($rule['id'] ?? 0);
				if (!isset($usedIds[$ruleId][$tableCode]))
				{
					continue;
				}

				try
				{
					$titles[$tableCode][PermissionDictionary::getTableRuleValue($ruleId)] = $provider->getText($rule);
				}
				catch (\Throwable $exception)
				{
					$this->logRuleTitlesError($exception);
				}
			}
		}

		return $titles;
	}

	private function logRuleTitlesError(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	public function ownsPermissionId(int|string $permissionId): bool
	{
		if (!is_string($permissionId))
		{
			return false;
		}

		return str_starts_with($permissionId, self::PLACEHOLDER_PREFIX)
			|| PermissionDictionary::isTableGroupPermission($permissionId)
			|| PermissionDictionary::isTableRowPermission($permissionId)
		;
	}

	protected function getEditAction(): string
	{
		return ActionDictionary::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS;
	}
}
