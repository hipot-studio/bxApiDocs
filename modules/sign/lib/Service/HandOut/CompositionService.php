<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Sign\Item\HandOut\CompositionPage;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutItemCollection;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;

/**
 * The composition of a hand-out operation, read back for the person who started it.
 *
 * Read page by page: a hand-out is as often a whole department as one person, and the composition of it
 * is written in full at the press of the button. A page that came back empty is not an answer about an
 * empty operation - the queue writes the results of the positions as it reaches them, and until then a
 * position stands in the composition as a waiting one.
 *
 * Nothing is checked here: the operation reaches the service already loaded, and whose it is has been
 * decided before that. The service reads what it is given and adds up nothing else.
 */
class CompositionService
{
	public const MAX_PAGE_SIZE = 200;

	public function __construct(
		private readonly HandOutRepository $handOutRepository,
	)
	{
	}

	/**
	 * @param int $page one-based page number
	 * @param int $pageSize how many positions the page holds at most
	 */
	public function readPage(HandOut $handOut, int $page, int $pageSize): CompositionPage
	{
		$handOutId = $handOut->getId();
		if ($handOutId < 1 || $page < 1 || $pageSize < 1)
		{
			return $this->emptyPage($page, $pageSize);
		}

		$pageSize = min($pageSize, self::MAX_PAGE_SIZE);
		$items = $this->handOutRepository->listItemsPageByNumber($handOutId, $page, $pageSize);

		$counts = $this->handOutRepository->countItemsByStatus($handOutId);

		return new CompositionPage(
			items: $items,
			page: $page,
			pageSize: $pageSize,
			totalCount: $handOut->recipientCount,
			issuedCount: $counts[HandOutItemStatus::Issued->value] ?? 0,
			// a recipient skipped over their data and a copy that failed to build are one thing for the
			// initiator: the employee has not got their documents
			failedCount: ($counts[HandOutItemStatus::Skipped->value] ?? 0)
				+ ($counts[HandOutItemStatus::Failed->value] ?? 0),
			lastIssuedAt: $this->handOutRepository->getLastIssuedAt($handOutId),
		);
	}

	private function emptyPage(int $page, int $pageSize): CompositionPage
	{
		return new CompositionPage(
			items: HandOutItemCollection::emptyList(),
			page: max($page, 0),
			pageSize: max($pageSize, 0),
			totalCount: 0,
			issuedCount: 0,
			failedCount: 0,
			lastIssuedAt: null,
		);
	}
}
