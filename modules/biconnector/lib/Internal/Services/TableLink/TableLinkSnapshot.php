<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;

/**
 * The saved links read once and kept in memory, for TableLinkGraph to walk without queries. A link put or
 * forgotten here changes only the copy: it lets a batch of writes be checked before any of them is made. A link saved
 * or deleted goes to the database and to the copy: a batch of writes reads the links it has already written.
 */
final class TableLinkSnapshot extends TableLinkRepository
{
	/** @var array<string, TableLink> */
	private array $links = [];

	/** @var array<string, array<string, true>> Codes of the children by the code of their parent. */
	private array $childrenByParent = [];

	/**
	 * @param TableLink[] $links
	 */
	public function __construct(array $links)
	{
		parent::__construct();

		foreach ($links as $link)
		{
			$this->put($link);
		}
	}

	public function put(TableLink $link): void
	{
		$this->forget($link->getTableCode());
		$this->links[$link->getTableCode()] = $link;
		$this->childrenByParent[$link->getParentTableCode()][$link->getTableCode()] = true;
	}

	public function forget(string $tableCode): void
	{
		$link = $this->links[$tableCode] ?? null;
		if ($link === null)
		{
			return;
		}

		unset($this->links[$tableCode], $this->childrenByParent[$link->getParentTableCode()][$tableCode]);
		if (empty($this->childrenByParent[$link->getParentTableCode()]))
		{
			unset($this->childrenByParent[$link->getParentTableCode()]);
		}
	}

	public function save(TableLink $link): void
	{
		parent::save($link);
		$this->put($link);
	}

	public function deleteByTableCodes(array $tableCodes): int
	{
		$deleted = parent::deleteByTableCodes($tableCodes);
		foreach ($tableCodes as $tableCode)
		{
			$this->forget((string)$tableCode);
		}

		return $deleted;
	}

	public function findByTableCodes(array $tableCodes): array
	{
		$links = [];
		foreach ($tableCodes as $tableCode)
		{
			if (isset($this->links[(string)$tableCode]))
			{
				$links[(string)$tableCode] = $this->links[(string)$tableCode];
			}
		}

		return $links;
	}

	public function findByParentTableCodes(array $parentTableCodes): array
	{
		$links = [];
		foreach (array_unique(array_map('strval', $parentTableCodes)) as $parentTableCode)
		{
			foreach (array_keys($this->childrenByParent[$parentTableCode] ?? []) as $tableCode)
			{
				$links[] = $this->links[$tableCode];
			}
		}

		return $links;
	}

	public function findAll(): array
	{
		return array_values($this->links);
	}
}
