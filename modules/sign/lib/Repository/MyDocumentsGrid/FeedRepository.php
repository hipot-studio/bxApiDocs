<?php

namespace Bitrix\Sign\Repository\MyDocumentsGrid;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Item\HandOut\IssuedRecordFeedPosition;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridFilter;
use Bitrix\Sign\Item\MyDocumentsGrid\MemberFeedPosition;
use Bitrix\Sign\Item\MyDocumentsGrid\MyDocumentsFilter;
use Bitrix\Sign\Repository\HandOut\IssuedRecordRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Type\DateTime as SignDateTime;
use Bitrix\Sign\Type\MyDocumentsGrid\FeedColumn;

/**
 * The page of the "My documents" feed that merges the KEDO rows with the handed-out documents.
 *
 * Both sources go into one UNION ALL, ordered and cut by the database: the page costs one query that
 * hands back the keys of its own rows, whatever its depth. The order is the relevance first (a KEDO row
 * waiting for the employee opens the feed), then the newest event, then the source and the identifiers of
 * the row, so the order is total and neighbouring pages neither skip nor repeat a row.
 */
class FeedRepository
{
	public function __construct(
		private readonly MemberRepository $memberRepository,
		private readonly IssuedRecordRepository $issuedRecordRepository,
	)
	{
	}

	/**
	 * @param list<string> $handedOutDocumentStatuses
	 * @return list<MemberFeedPosition|IssuedRecordFeedPosition> the rows of the page in the order of the feed
	 */
	public function listPage(
		int $userId,
		int $limit,
		int $offset,
		?MyDocumentsFilter $kedoFilter,
		IssuedRecordGridFilter $handedOutFilter,
		array $handedOutDocumentStatuses,
	): array
	{
		if ($userId < 1 || $limit < 1 || $offset < 0)
		{
			return [];
		}

		$queries = $this->memberRepository->getMyDocumentsGridFeedQueries($userId, $kedoFilter);
		$handedOutQuery = $this->issuedRecordRepository->getGridFeedQuery(
			$userId,
			$handedOutDocumentStatuses,
			$handedOutFilter,
		);
		if ($handedOutQuery !== null)
		{
			$queries[] = $handedOutQuery;
		}

		$query = array_shift($queries);
		if ($query === null)
		{
			return [];
		}

		foreach ($queries as $unitedQuery)
		{
			$query->unionAll($unitedQuery);
		}
		$query
			->addUnionOrder(FeedColumn::RELEVANCE)
			->addUnionOrder(FeedColumn::EVENT_DATE, 'DESC')
			->addUnionOrder(FeedColumn::SOURCE)
			->addUnionOrder(FeedColumn::OPERATION_ID, 'DESC')
			->addUnionOrder(FeedColumn::ROW_ID, 'DESC')
			->setUnionLimit($limit)
			->setUnionOffset($offset)
		;

		return array_map($this->makePosition(...), $query->fetchAll());
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function makePosition(array $row): MemberFeedPosition|IssuedRecordFeedPosition
	{
		$eventDate = $row[FeedColumn::EVENT_DATE] ?? null;
		$eventDate = $eventDate instanceof DateTime ? $eventDate : null;

		if ((int)$row[FeedColumn::SOURCE] === FeedColumn::SOURCE_HANDED_OUT)
		{
			return new IssuedRecordFeedPosition(
				operationId: (int)$row[FeedColumn::OPERATION_ID],
				documentId: (int)$row[FeedColumn::ROW_ID],
				dateIssued: SignDateTime::createFromMainDateTimeOrNull($eventDate),
			);
		}

		return new MemberFeedPosition(
			memberId: (int)$row[FeedColumn::ROW_ID],
			relevance: (int)$row[FeedColumn::RELEVANCE],
			eventDate: $eventDate,
		);
	}
}
