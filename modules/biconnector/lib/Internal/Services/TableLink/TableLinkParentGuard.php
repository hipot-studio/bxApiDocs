<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\TableGroup\SystemTableGroupMap;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Data\DeleteResult;

/**
 * A dataset that is the parent of a link between tables is not deleted until its child tables are unlinked.
 */
class TableLinkParentGuard
{
	private readonly TableLinkRepository $repository;

	public function __construct(?TableLinkRepository $repository = null)
	{
		$this->repository = $repository ?? new TableLinkRepository();
	}

	/**
	 * @param array $primary The normalized primary of the dataset.
	 * @param \Closure(): DeleteResult $delete Deletes the dataset; called only when nothing depends on it.
	 */
	public function deleteDataset(array $primary, \Closure $delete): DeleteResult
	{
		$tableCode = $this->findTableCode($primary);
		$children = $tableCode !== null ? $this->repository->findByParentTableCodes([$tableCode]) : [];
		// A dataset named like a system table does not own the links of that table: they stay with it.
		// Checked only when there are children: the check reads the CRM catalogs.
		if ($children !== [] && !SystemTableGroupMap::isReservedCode($tableCode))
		{
			return (new DeleteResult())->addError($this->buildRefusal($children));
		}

		return $delete();
	}

	private function findTableCode(array $primary): ?string
	{
		$row = ExternalDatasetTable::getByPrimary($primary, ['select' => ['NAME']])->fetch();

		return is_array($row) ? (string)$row['NAME'] : null;
	}

	/**
	 * @param TableLink[] $children
	 */
	private function buildRefusal(array $children): UserFacingError
	{
		$tableCodes = array_map(static fn(TableLink $link): string => $link->getTableCode(), $children);
		$tableCodes = array_unique($tableCodes);
		sort($tableCodes, SORT_STRING);

		$message = Loc::getMessage(
			'BICONNECTOR_TABLE_LINK_PARENT_HAS_CHILDREN',
			['#TABLES#' => implode(', ', $tableCodes)],
		);

		return new UserFacingError(
			(string)$message,
			TableLinkError::PARENT_HAS_CHILDREN,
			['tableCodes' => $tableCodes],
		);
	}
}
