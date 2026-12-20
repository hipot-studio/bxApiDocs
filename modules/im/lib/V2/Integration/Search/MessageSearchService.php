<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Search;

use Bitrix\Im\V2\Common\ContextCustomer;
use Bitrix\Im\V2\Integration\Search\Enrichment\PortionEnricher;
use Bitrix\Im\V2\Integration\Search\Query\MessageSearchQuery;
use Bitrix\Im\V2\Integration\Search\Result\MessageSearchItem;
use Bitrix\Im\V2\Integration\Search\Result\MessageSearchItemCollection;
use Bitrix\Im\V2\Integration\Search\Result\Portion;
use Bitrix\Im\V2\Logger;
use Bitrix\Main\Config\Option;

/**
 * Filters fully consumed public search windows by the current access and hygiene rules.
 */
class MessageSearchService
{
	use ContextCustomer;

	/** index.max_result_window of the engine */
	private const WINDOW_CAP = 10000;

	private const DEFAULT_SCAN_BUDGET = 500;

	public function __construct(
		private readonly SearchAdapter $adapter,
		private readonly PortionEnricher $enricher,
		private readonly HygieneRegistry $hygieneRegistry,
	)
	{}

	public function search(MessageSearchQuery $query): Portion
	{
		// fail closed: without a default active site the entry is not written either, and a query
		// against a foreign index would answer for the wrong portal
		$siteId = SiteHelper::getSiteId();
		if ($siteId === null)
		{
			return Portion::error(new SearchError(SearchError::SERVICE_UNAVAILABLE));
		}

		if (!$this->adapter->beginRead())
		{
			return Portion::error(new SearchError(SearchError::SERVICE_UNAVAILABLE));
		}

		try
		{
			$userId = $this->getContext()->getUserId();
			$budget = $this->getScanBudget();

			$cursor = $query->offset;
			$scanned = 0;
			/** @var MessageSearchItem[] $rows */
			$rows = [];
			$exhausted = false;

			while (count($rows) < $query->limit && $scanned < $budget)
			{
				$size = min(
					$query->limit - count($rows),
					$budget - $scanned,
					self::WINDOW_CAP - $cursor,
				);
				if ($size <= 0)
				{
					break;
				}

				$window = $this->adapter->searchMessages($query, $siteId, $cursor, $size);
				if ($window === null)
				{
					return Portion::error(new SearchError(SearchError::SERVICE_UNAVAILABLE));
				}

				$cursor += $window->positions;
				$scanned += $window->positions;

				$items = $this->enricher->enrichAndFilter($window->records, $userId);
				try
				{
					$nonIndexable = array_fill_keys($this->hygieneRegistry->nonIndexableOf(array_map(
						static fn (MessageSearchItem $item): int => $item->messageId,
						$items,
					)), true);
				}
				catch (\Throwable $exception)
				{
					(new Logger('message-search-facade'))->logArray([
						'type' => 'hygieneFailure',
						'exception' => $exception::class,
						'code' => $exception->getCode(),
					]);

					return Portion::error(new SearchError(SearchError::SERVICE_UNAVAILABLE));
				}

				foreach ($items as $item)
				{
					if (!isset($nonIndexable[$item->messageId]))
					{
						$rows[] = $item;
					}
				}

				$exhausted = $window->exhausted ?? ($window->positions < ($window->capacity ?? $size));
				if ($exhausted)
				{
					break;
				}
			}

			return $this->buildPortion($rows, $cursor, $exhausted);
		}
		finally
		{
			$this->adapter->endRead();
		}
	}

	/**
	 * @param MessageSearchItem[] $rows
	 */
	private function buildPortion(
		array $rows,
		int $cursor,
		bool $exhausted,
	): Portion
	{
		$collection = new MessageSearchItemCollection(...$rows);

		if ($rows === [])
		{
			// Do not expose the existence of inaccessible matches through a continuation.
			return new Portion($collection);
		}

		return new Portion($collection, $cursor, !$exhausted && $cursor < self::WINDOW_CAP);
	}

	private function getScanBudget(): int
	{
		return max(1, (int)Option::get('im', 'message_search_scan_budget', self::DEFAULT_SCAN_BUDGET));
	}
}
