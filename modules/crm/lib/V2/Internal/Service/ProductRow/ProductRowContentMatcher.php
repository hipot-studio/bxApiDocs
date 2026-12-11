<?php

namespace Bitrix\Crm\V2\Internal\Service\ProductRow;

use Bitrix\Crm\Comparer\ProductRowComparer;
use Bitrix\Crm\ProductRow;
use Bitrix\Crm\ProductRowCollection;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\ORM\Objectify\State;

/**
 * Answers the content equality questions of one Item::setProductRows call
 * with the result of ProductRow::isEqualTo, but without comparing every pair of rows.
 *
 * Each row is serialized once. The call only adds new rows to the item and removes rows from it,
 * which changes nothing but the owner reference of the moved row, and the comparer ignores it.
 *
 * @internal
 */
final class ProductRowContentMatcher
{
	/** Original rows that were not provided by ID */
	private const CANDIDATES = 0;
	/** Rows a current row may match to be kept */
	private const PROVIDED = 1;

	private readonly ProductRowContentIndex $index;
	private readonly ProductRowComparer $comparer;
	/** @var array<int, int> object id => occurrence */
	private array $occurrences = [];
	/** @var array<int, ProductRow> object id => row, keeps the object ids taken */
	private array $rows = [];
	/** @var array<int, ProductRow> occurrence => candidate */
	private array $candidateRows = [];

	private function __construct()
	{
		$this->index = new ProductRowContentIndex();
		$this->comparer = new ProductRowComparer();
	}

	/**
	 * @param ProductRowCollection|null $currentRows
	 * @param ProductRow[] $rowsToSave
	 * @param ProductRow[] $providedRows
	 * @param array<int, true> $excludedRowIds
	 * @param array $logContext
	 *
	 * @return self|null null when the rows may behave differently from plain product rows
	 */
	public static function create(
		mixed $currentRows,
		array $rowsToSave,
		array $providedRows,
		array $excludedRowIds,
		array $logContext = [],
	): ?self
	{
		$refusal = self::getRefusal($currentRows, $rowsToSave, $providedRows);
		if ($refusal !== null)
		{
			Container::getInstance()->getLogger('Default')->warning(
				'{method}: product rows are matched pair by pair: {refusal}',
				['method' => __METHOD__, 'refusal' => $refusal] + $logContext,
			);

			return null;
		}

		$matcher = new self();
		if ($rowsToSave === [] && $providedRows === [])
		{
			return $matcher;
		}

		foreach ($currentRows?->getAll() ?? [] as $row)
		{
			$occurrence = $matcher->remember($row);
			$rowId = (int)$row->getId();
			if (!($rowId > 0 && isset($excludedRowIds[$rowId])))
			{
				$matcher->index->join(self::CANDIDATES, $occurrence);
				$matcher->candidateRows[$occurrence] = $row;
			}
		}
		foreach ($providedRows as $row)
		{
			$matcher->index->join(self::PROVIDED, $matcher->remember($row));
		}

		return $matcher;
	}

	private static function getRefusal(mixed $currentRows, array $rowsToSave, array $providedRows): ?string
	{
		if ($currentRows !== null && !($currentRows instanceof ProductRowCollection))
		{
			return 'unexpected collection ' . get_debug_type($currentRows);
		}

		foreach ([$currentRows?->getAll() ?? [], $rowsToSave, $providedRows] as $rows)
		{
			foreach ($rows as $row)
			{
				// a subclass may override the comparison or the serialization
				if (get_class($row) !== ProductRow::class)
				{
					return 'unexpected row ' . get_class($row);
				}
			}
		}

		foreach ($rowsToSave as $row)
		{
			// saveProduct does not simply add such a row to the collection
			if ($row->sysGetState() !== State::RAW || $row->sysHasPrimary())
			{
				return 'new row with an ID or a state';
			}
		}

		return null;
	}

	public function hasEqualCandidate(ProductRow $row): bool
	{
		return $this->hasEqual(self::CANDIDATES, $row);
	}

	public function takeEqualCandidate(ProductRow $row): ?ProductRow
	{
		if (!$this->index->hasMembers(self::CANDIDATES))
		{
			return null;
		}

		$occurrence = $this->remember($row);
		$snapshot = $this->index->getSnapshot($occurrence);
		foreach ($this->index->getCandidateOccurrences(self::CANDIDATES, $occurrence) as $candidate => $content)
		{
			if ($this->comparer->areEquals($snapshot, $content))
			{
				$this->index->leave(self::CANDIDATES, $candidate);

				return $this->candidateRows[$candidate];
			}
		}

		return null;
	}

	public function addCandidate(ProductRow $row): void
	{
		$occurrence = $this->remember($row);
		$this->index->join(self::CANDIDATES, $occurrence);
		$this->candidateRows[$occurrence] = $row;
	}

	public function hasEqualProvided(ProductRow $row): bool
	{
		return $this->hasEqual(self::PROVIDED, $row);
	}

	private function hasEqual(int $group, ProductRow $row): bool
	{
		if (!$this->index->hasMembers($group))
		{
			return false;
		}

		$occurrence = $this->remember($row);
		$snapshot = $this->index->getSnapshot($occurrence);
		foreach ($this->index->getCandidates($group, $occurrence) as $candidate)
		{
			if ($this->comparer->areEquals($snapshot, $candidate))
			{
				return true;
			}
		}

		return false;
	}

	private function remember(ProductRow $row): int
	{
		$objectId = spl_object_id($row);
		if (!isset($this->occurrences[$objectId]))
		{
			$this->occurrences[$objectId] = $this->index->add($row->toArray());
			$this->rows[$objectId] = $row;
		}

		return $this->occurrences[$objectId];
	}
}
