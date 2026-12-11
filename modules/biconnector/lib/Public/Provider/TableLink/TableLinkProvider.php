<?php

namespace Bitrix\BIConnector\Public\Provider\TableLink;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;

/**
 * Reads the links between tables in the model of TableLink::toArray().
 * Rights are checked by the callers.
 */
class TableLinkProvider
{
	private readonly TableLinkRepository $repository;

	public function __construct(?TableLinkRepository $repository = null)
	{
		$this->repository = $repository ?? new TableLinkRepository();
	}

	public function getForTable(string $tableCode): ?array
	{
		return $this->repository->findByTableCode($tableCode)?->toArray();
	}

	/**
	 * @param string[] $tableCodes
	 * @return array<string, array> By the code of the child table; tables without a link are absent.
	 */
	public function getForTables(array $tableCodes): array
	{
		return array_map(
			static fn(TableLink $link): array => $link->toArray(),
			$this->repository->findByTableCodes($tableCodes),
		);
	}

	/**
	 * @return array[]
	 */
	public function getAll(): array
	{
		return array_map(
			static fn(TableLink $link): array => $link->toArray(),
			$this->repository->findAll(),
		);
	}
}
