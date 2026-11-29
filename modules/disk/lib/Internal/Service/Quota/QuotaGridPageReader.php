<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Main\Application;
use Bitrix\Main\UI\Filter\Options as FilterOptions;
use Bitrix\Main\UI\PageNavigation;

/**
 * Reads the page of the limits list the grid is about to show.
 *
 * The order is the one the administrator saved, as long as its column is on the screen: a list
 * ordered by a column nobody can see would look unordered, while the saved value waits for the
 * column to come back.
 */
final class QuotaGridPageReader
{
	private const SORT_COLUMNS = [
		QuotaListProvider::SORT_QUOTA => QuotaGridRows::COLUMN_QUOTA,
		QuotaListProvider::SORT_USED => QuotaGridRows::COLUMN_USED,
		QuotaListProvider::SORT_USAGE => QuotaGridRows::COLUMN_USAGE,
	];

	public function __construct(
		private readonly QuotaListProvider $provider,
		private readonly QuotaListFilter $filter,
	)
	{
	}

	/**
	 * @param PageNavigation $navigation Navigation of the grid; it learns the number of rows found.
	 * @param array<string, string> $sorting Value of $options->getSorting()['sort'].
	 * @param string[] $visibleColumns Identifiers of the columns on the screen.
	 * @return array{items: array[], total: int, isFilterApplied: bool, failed: bool}
	 */
	public function read(PageNavigation $navigation, array $sorting, array $visibleColumns): array
	{
		$criteria = null;

		try
		{
			$criteria = $this->filter->fromOptions(
				(new FilterOptions(QuotaListFilter::FILTER_ID))->getFilter($this->filter->getFields()),
			);
			[$sort, $order] = $this->resolveOrder($sorting, $visibleColumns);
			$page = $this->readPage($navigation, $criteria, $sort, $order);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$navigation->setRecordCount(0);

			return [
				'items' => [],
				'total' => 0,
				'isFilterApplied' => $this->isFilterApplied($criteria),
				'failed' => true,
			];
		}

		return [
			'items' => $page['items'],
			'total' => $page['total'],
			'isFilterApplied' => $this->isFilterApplied($criteria),
			'failed' => false,
		];
	}

	/**
	 * @param array<string, string> $sorting
	 * @param string[] $visibleColumns
	 * @return array{0: string|null, 1: string|null} Column and direction, nulls for the order by default.
	 */
	private function resolveOrder(array $sorting, array $visibleColumns): array
	{
		$sort = (string)array_key_first($sorting);
		$order = is_string($sorting[$sort] ?? null) ? strtolower($sorting[$sort]) : '';

		if (
			!QuotaListProvider::isSortSupported($sort)
			|| !QuotaListProvider::isOrderSupported($order)
			|| !in_array(self::SORT_COLUMNS[$sort], $visibleColumns, true)
		)
		{
			return [null, null];
		}

		return [$sort, $order];
	}

	/**
	 * A page past the last one is what is left of an address kept while the list was getting shorter:
	 * the last page that exists is read instead of an empty one.
	 *
	 * @return array{items: array[], total: int}
	 */
	private function readPage(
		PageNavigation $navigation,
		QuotaListCriteria $criteria,
		?string $sort,
		?string $order,
	): array
	{
		$page = $this->provider->getPage($navigation->getOffset(), $navigation->getLimit(), $criteria, $sort, $order);
		$navigation->setRecordCount($page['total']);

		if ($page['items'] === [] && $page['total'] > 0 && $navigation->getCurrentPage() > 1)
		{
			$navigation->setCurrentPage($navigation->getPageCount());
			$page = $this->provider->getPage(
				$navigation->getOffset(),
				$navigation->getLimit(),
				$criteria,
				$sort,
				$order,
			);
			$navigation->setRecordCount($page['total']);
		}

		return $page;
	}

	private function isFilterApplied(?QuotaListCriteria $criteria): bool
	{
		return $criteria !== null && !$criteria->isEmpty();
	}
}
