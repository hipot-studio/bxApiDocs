<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\StoreDocumentTable;

/**
 * Reads a page of the list of store documents.
 *
 * One query answers the whole page. The old layer read the document again for every row it had already
 * fetched - the editor provider it built per row cost two more queries each - and none of that is needed
 * here: the query below selects exactly the fields the answer is made of.
 */
final class StoreDocumentListService
{
	/**
	 * Columns of the query behind every field of the answer. A field left out of the request is not read.
	 * The title falls back to the name of the type, so it needs the type alongside; the state is worked
	 * out of two columns at once.
	 */
	private const FIELD_COLUMNS = [
		'id' => ['ID'],
		'title' => ['TITLE', 'DOC_TYPE'],
		'docType' => ['DOC_TYPE'],
		'docNumber' => ['DOC_NUMBER'],
		'status' => ['STATUS', 'WAS_CANCELLED'],
		'total' => ['TOTAL', 'CURRENCY'],
		'dateCreate' => ['DATE_CREATE'],
		'dateModify' => ['DATE_MODIFY'],
		'dateDocument' => ['DATE_DOCUMENT'],
		'contractorId' => ['CONTRACTOR_ID'],
	];

	private const RESPONSIBLE_FIELD = 'responsible';

	/** Fields of the employee behind the reference, aliased so that they arrive flat under a name of ours. */
	private const RESPONSIBLE_COLUMNS = [
		'name' => 'NAME',
		'lastName' => 'LAST_NAME',
		'secondName' => 'SECOND_NAME',
		'photoId' => 'PERSONAL_PHOTO',
	];

	private const ORDER = ['DATE_MODIFY' => 'DESC'];

	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * @param string[] $documentTypes types to list; the right to read is held by type
	 * @param array $fields fields of the answer as the request asks for them; an empty list means every field
	 * @param int[] $ids ids to narrow the page down to, to refresh the rows the caller already holds
	 *
	 * @return array rows of the query, in the shape the mapper of the list expects
	 *
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 */
	public function list(
		array $documentTypes,
		array $fields,
		?string $search,
		array $ids,
		int $limit,
		int $offset,
	): array
	{
		$this->accessSupport->assertDocumentListAccess($documentTypes);

		return StoreDocumentTable::getList([
			'select' => self::buildSelect($fields),
			'filter' => $this->buildFilter($documentTypes, $search, $ids),
			'order' => self::ORDER,
			// Pagination belongs to the platform; the query only keeps it within what the database accepts.
			'limit' => max($limit, 1),
			'offset' => max($offset, 0),
		])->fetchAll();
	}

	private function buildFilter(array $documentTypes, ?string $search, array $ids): array
	{
		$filter = [
			'@DOC_TYPE' => array_values(array_map(static fn($type): string => (string)$type, $documentTypes)),
		];

		if ($search !== null && $search !== '')
		{
			$filter['=%TITLE'] = '%' . $search . '%';
		}

		// Both access filters go in as one nested group, joined by "and" with everything above.
		$accessFilters = $this->accessSupport->getAccessFilters(StoreDocumentTable::class);
		if ($accessFilters !== [])
		{
			$filter[] = $accessFilters;
		}

		if ($ids !== [])
		{
			$filter['@ID'] = array_values(array_map(static fn($id): int => (int)$id, $ids));
		}

		return $filter;
	}

	private static function buildSelect(array $fields): array
	{
		$columns = [];
		foreach (self::FIELD_COLUMNS as $field => $fieldColumns)
		{
			if (!self::isRequested($field, $fields))
			{
				continue;
			}

			foreach ($fieldColumns as $column)
			{
				$columns[$column] = $column;
			}
		}

		$select = array_values($columns);

		if (self::isRequested(self::RESPONSIBLE_FIELD, $fields))
		{
			// The id of the employee is what tells a document with no responsible from one with it,
			// so it comes along with any field of the employee that was asked for.
			$select[] = 'RESPONSIBLE_ID';

			$nested = $fields[self::RESPONSIBLE_FIELD] ?? null;
			$nested = is_array($nested) ? $nested : [];
			foreach (self::RESPONSIBLE_COLUMNS as $nestedField => $column)
			{
				if (self::isRequested($nestedField, $nested))
				{
					$select['RESPONSIBLE_' . $column] = 'RESPONSIBLE.' . $column;
				}
			}
		}

		return $select;
	}

	/**
	 * A field asked for by value alone is named by value; a field asked for a level deeper is named by key.
	 * An empty list means every field of this level.
	 */
	private static function isRequested(string $field, array $fields): bool
	{
		return $fields === []
			|| in_array($field, $fields, true)
			|| array_key_exists($field, $fields)
		;
	}
}
