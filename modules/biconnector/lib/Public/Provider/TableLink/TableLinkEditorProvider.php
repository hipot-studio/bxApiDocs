<?php

namespace Bitrix\BIConnector\Public\Provider\TableLink;

use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkErrorPresenter;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkReadService;
use Bitrix\Main\Result;

/**
 * What the window of a link between table rows reads: the links of the tables, the parents a table can get,
 * the keys of a parent and the roles removing a link affects. The errors come as phrases. Rights and the flag are
 * checked by the callers.
 */
class TableLinkEditorProvider
{
	/**
	 * The source of a table of the product, see getLinkParents().
	 */
	public const SOURCE_SYSTEM = TableLinkReadService::SOURCE_SYSTEM;

	private readonly TableLinkReadService $service;
	private readonly TableLinkErrorPresenter $presenter;

	public function __construct(
		?TableLinkReadService $service = null,
		?TableLinkErrorPresenter $presenter = null,
	)
	{
		$this->presenter = $presenter ?? new TableLinkErrorPresenter();
		$this->service = $service ?? new TableLinkReadService(presenter: $this->presenter);
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array{links: array<string, array>, tables: array<string, array>}
	 */
	public function getLinks(array $tableCodes): array
	{
		return $this->service->getLinks($tableCodes);
	}

	/**
	 * @return array{links: array<string, array>, tables: array<string, array>} The answer of getLinks() for every
	 *     table of the catalog.
	 */
	public function getCatalogLinks(): array
	{
		return $this->service->getCatalogLinks();
	}

	/**
	 * @return list<array{code: string, name: string, source: string, groups: list<array{id: string, name: string}>}>
	 *     The parents the table can get, by name; none when it cannot be linked.
	 */
	public function getLinkParents(string $tableCode): array
	{
		return $this->service->getLinkParents($tableCode);
	}

	/**
	 * @return list<array> The fields of the table a link can stand on, in the order of the description.
	 */
	public function getLinkFields(string $tableCode): array
	{
		return $this->service->getLinkFields($tableCode);
	}

	/**
	 * @return array|null The roles removing or changing the saved link of the table affects; null - no link.
	 */
	public function getWidenRoles(string $tableCode): ?array
	{
		return $this->service->getWidenRoles($tableCode);
	}

	/**
	 * @return Result Data: {parentTableCode, keys, defaultKey}; the error is a UserFacingError about the parent.
	 */
	public function getParentKeys(string $parentTableCode, string $tableCode): Result
	{
		$result = $this->service->getParentKeys($parentTableCode, $tableCode);
		if ($result->isSuccess())
		{
			return $result;
		}

		$presented = new Result();
		foreach ($result->getErrors() as $error)
		{
			$presented->addError($this->presenter->present($error, $tableCode, $parentTableCode));
		}

		return $presented;
	}
}
