<?php

namespace Bitrix\BIConnector\Internal\Repository;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Model\TableLinkTable;
use Bitrix\BIConnector\Internal\Repository\Mapper\TableLinkMapper;
use Bitrix\Main\Application;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Repository\Exception\PersistenceException;

/**
 * Links between tables.
 */
class TableLinkRepository
{
	private const CODES_CHUNK_SIZE = 500;

	private readonly TableLinkMapper $mapper;

	public function __construct(?TableLinkMapper $mapper = null)
	{
		$this->mapper = $mapper ?? new TableLinkMapper();
	}

	public function findByTableCode(string $tableCode): ?TableLink
	{
		return $this->findByTableCodes([$tableCode])[$tableCode] ?? null;
	}

	/**
	 * @param string[] $tableCodes
	 * @return array<string, TableLink> By the code of the child table.
	 */
	public function findByTableCodes(array $tableCodes): array
	{
		$links = [];
		foreach ($this->fetchByCodes('@TABLE_CODE', $tableCodes) as $link)
		{
			$links[$link->getTableCode()] = $link;
		}

		return $links;
	}

	/**
	 * @param string[] $parentTableCodes
	 * @return TableLink[] The links whose parent is one of the tables, by ID ascending within a chunk of codes.
	 */
	public function findByParentTableCodes(array $parentTableCodes): array
	{
		return $this->fetchByCodes('@PARENT_TABLE_CODE', $parentTableCodes);
	}

	/**
	 * @return TableLink[] By ID ascending.
	 */
	public function findAll(): array
	{
		return $this->fetchLinks(['order' => ['ID' => 'ASC']]);
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return TableLink[] The links where any of the tables is the child or the parent, by ID ascending.
	 */
	public function findTouching(array $tableCodes): array
	{
		if ($tableCodes === [])
		{
			return [];
		}

		return $this->fetchLinks([
			'filter' => [
				'LOGIC' => 'OR',
				'@TABLE_CODE' => $tableCodes,
				'@PARENT_TABLE_CODE' => $tableCodes,
			],
			'order' => ['ID' => 'ASC'],
		]);
	}

	/**
	 * Adds a link without an ID and updates the link with one.
	 *
	 * @throws DuplicateEntryException When the table already has another link.
	 * @throws PersistenceException
	 */
	public function save(TableLink $link): void
	{
		$fields = $this->mapper->toOrmFields($link);
		$id = (int)$link->getId();

		try
		{
			$result = $id > 0 ? TableLinkTable::update($id, $fields) : TableLinkTable::add($fields);
		}
		catch (DuplicateEntryException $e)
		{
			throw $e;
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException('Unable to save table link', errors: $result->getErrorMessages());
		}

		if ($id <= 0)
		{
			$link->setId((int)$result->getId());
		}
	}

	/**
	 * @param string[] $tableCodes
	 * @return int The number of deleted links.
	 */
	public function deleteByTableCodes(array $tableCodes): int
	{
		return $this->deleteByCodes('@TABLE_CODE', $tableCodes);
	}

	/**
	 * @return int The number of deleted links.
	 */
	public function deleteAll(): int
	{
		TableLinkTable::deleteByFilter(['>ID' => 0]);

		return Application::getConnection()->getAffectedRowsCount();
	}

	private function deleteByCodes(string $filterKey, array $codes): int
	{
		$codes = $this->normalizeCodes($codes);
		if ($codes === [])
		{
			return 0;
		}

		$connection = Application::getConnection();
		$deleted = 0;
		foreach (array_chunk($codes, self::CODES_CHUNK_SIZE) as $chunk)
		{
			TableLinkTable::deleteByFilter([$filterKey => $chunk]);
			$deleted += $connection->getAffectedRowsCount();
		}

		return $deleted;
	}

	/**
	 * @return TableLink[]
	 */
	private function fetchByCodes(string $filterKey, array $codes): array
	{
		$codes = $this->normalizeCodes($codes);
		if ($codes === [])
		{
			return [];
		}

		$links = [];
		foreach (array_chunk($codes, self::CODES_CHUNK_SIZE) as $chunk)
		{
			array_push($links, ...$this->fetchLinks([
				'filter' => [$filterKey => $chunk],
				'order' => ['ID' => 'ASC'],
			]));
		}

		return $links;
	}

	/**
	 * @return TableLink[]
	 */
	private function fetchLinks(array $parameters): array
	{
		$links = [];
		$rows = TableLinkTable::getList($parameters);
		while ($row = $rows->fetch())
		{
			$links[] = $this->mapper->toEntity($row);
		}

		return $links;
	}

	/**
	 * @return string[]
	 */
	private function normalizeCodes(array $codes): array
	{
		$codes = array_map('strval', $codes);

		return array_values(array_unique(array_filter($codes, static fn(string $code): bool => $code !== '')));
	}
}
