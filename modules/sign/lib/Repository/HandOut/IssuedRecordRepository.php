<?php

namespace Bitrix\Sign\Repository\HandOut;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Internal;
use Bitrix\Sign\Item\HandOut\IssuedRecord;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridFilter;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridPage;
use Bitrix\Sign\Service\HandOut\ServiceDocumentService;
use Bitrix\Sign\Type\DateTime;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\Member;
use Bitrix\Sign\Type\MyDocumentsGrid\FeedColumn;

class IssuedRecordRepository
{
	/**
	 * @param list<string> $documentStatuses
	 */
	public function listGridCandidatesByUser(
		int $userId,
		array $documentStatuses,
		int $limit,
		int $offset = 0,
		bool $countTotal = true,
		?IssuedRecordGridFilter $filter = null,
	): IssuedRecordGridPage
	{
		$documentStatuses = $this->normalizeStatuses($documentStatuses);
		if ($userId < 1 || $documentStatuses === [] || $limit < 1 || $offset < 0)
		{
			return new IssuedRecordGridPage([], 0);
		}

		$query = $this->addRecordSelect($this->buildBaseQuery($userId, $documentStatuses, $filter));
		$this->addFeedOrder($query)
			->setLimit($limit)
			->setOffset($offset)
		;
		$rows = $query->fetchAll();
		$totalCount = $countTotal ? (int)$query->queryCountTotal() : null;

		return new IssuedRecordGridPage($this->makeRecords($rows, $userId), $totalCount);
	}

	/**
	 * The rows of {@see self::listGridCandidatesByUser()} as the columns of the merged "My documents" feed
	 * ({@see FeedColumn}), with no order or limit of their own: the feed orders and cuts the union of all its
	 * sources at once. Null when there is nothing to read: no employee or no status.
	 *
	 * @param list<string> $documentStatuses
	 */
	public function getGridFeedQuery(
		int $userId,
		array $documentStatuses,
		?IssuedRecordGridFilter $filter = null,
	): ?Query
	{
		$documentStatuses = $this->normalizeStatuses($documentStatuses);
		if ($userId < 1 || $documentStatuses === [])
		{
			return null;
		}

		return $this->buildBaseQuery($userId, $documentStatuses, $filter)
			->addSelect(new ExpressionField(FeedColumn::SOURCE, (string)FeedColumn::SOURCE_HANDED_OUT))
			->addSelect(new ExpressionField(FeedColumn::RELEVANCE, (string)FeedColumn::HANDED_OUT_RELEVANCE))
			->addSelect(new ExpressionField(
				FeedColumn::EVENT_DATE,
				'%s',
				['HAND_OUT_ITEM.DATE_ISSUED'],
				['data_type' => 'datetime'],
			))
			->addSelect(new ExpressionField(FeedColumn::OPERATION_ID, '%s', ['CREATION_SOURCE_ENTITY_ID']))
			->addSelect(new ExpressionField(FeedColumn::ROW_ID, '%s', ['ID']))
		;
	}

	/**
	 * The full records of the given documents, under the same conditions as the listing: a document that is
	 * not handed out to this employee brings nothing back. The order is the caller's to restore.
	 *
	 * @param list<string> $documentStatuses
	 * @param list<int> $documentIds
	 * @return list<IssuedRecord>
	 */
	public function listGridRecordsByDocumentIds(int $userId, array $documentStatuses, array $documentIds): array
	{
		$documentStatuses = $this->normalizeStatuses($documentStatuses);
		$documentIds = array_values(array_unique(array_filter(
			array_map('intval', $documentIds),
			static fn(int $documentId): bool => $documentId > 0,
		)));
		if ($userId < 1 || $documentStatuses === [] || $documentIds === [])
		{
			return [];
		}

		$rows = $this->addRecordSelect($this->buildBaseQuery($userId, $documentStatuses, null))
			->whereIn('ID', $documentIds)
			->fetchAll()
		;

		return $this->makeRecords($rows, $userId);
	}

	/**
	 * The number of rows {@see self::listGridCandidatesByUser()} pages through, counted directly: no rows,
	 * no snapshots and no queryCountTotal() wrapper around the listing.
	 *
	 * @param list<string> $documentStatuses
	 */
	public function countGridCandidatesByUser(
		int $userId,
		array $documentStatuses,
		?IssuedRecordGridFilter $filter = null,
	): int
	{
		$documentStatuses = $this->normalizeStatuses($documentStatuses);
		if ($userId < 1 || $documentStatuses === [])
		{
			return 0;
		}

		$row = $this->buildBaseQuery($userId, $documentStatuses, $filter)
			->addSelect(Query::expr()->count('ID'), 'CNT')
			->fetch()
		;

		return $row === false ? 0 : (int)$row['CNT'];
	}

	private function addRecordSelect(Query $query): Query
	{
		return $query
			->addSelect('ID', 'DOCUMENT_ID')
			->addSelect('TITLE', 'DOCUMENT_TITLE')
			->addSelect('CREATION_SOURCE_ENTITY_ID', 'OPERATION_ID')
			->addSelect('HAND_OUT_ITEM.DATE_ISSUED', 'ISSUED_AT')
			->addSelect('HAND_OUT.CREATED_BY', 'ISSUED_BY_ID')
		;
	}

	/**
	 * The order of the merged feed within this source: {@see \Bitrix\Sign\Repository\MyDocumentsGrid\FeedRepository}.
	 */
	private function addFeedOrder(Query $query): Query
	{
		return $query
			->addOrder('HAND_OUT_ITEM.DATE_ISSUED', 'DESC')
			->addOrder('CREATION_SOURCE_ENTITY_ID', 'DESC')
			->addOrder('ID', 'DESC')
		;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<IssuedRecord>
	 */
	private function makeRecords(array $rows, int $userId): array
	{
		$snapshotMemberIds = $this->listSnapshotMemberIds(
			array_map(static fn(array $row): int => (int)$row['DOCUMENT_ID'], $rows),
			$userId,
		);
		$records = [];
		foreach ($rows as $row)
		{
			$documentId = (int)$row['DOCUMENT_ID'];
			$records[] = new IssuedRecord(
				operationId: (int)$row['OPERATION_ID'],
				documentId: $documentId,
				documentName: trim((string)$row['DOCUMENT_TITLE']),
				dateIssued: DateTime::createFromMainDateTimeOrNull($row['ISSUED_AT'] ?? null),
				snapshotMemberId: $snapshotMemberIds[$documentId] ?? null,
				issuedById: (int)$row['ISSUED_BY_ID'],
			);
		}

		return $records;
	}

	/**
	 * @param list<mixed> $documentStatuses
	 * @return list<string>
	 */
	private function normalizeStatuses(array $documentStatuses): array
	{
		return array_values(array_unique(array_filter(
			$documentStatuses,
			static fn(mixed $status): bool => is_string($status) && $status !== '',
		)));
	}

	/**
	 * @param list<string> $documentStatuses
	 */
	private function buildBaseQuery(int $userId, array $documentStatuses, ?IssuedRecordGridFilter $filter): Query
	{
		$query = Internal\DocumentTable::query()
			->registerRuntimeField(
				'HAND_OUT_ITEM',
				new Reference(
					'HAND_OUT_ITEM',
					Internal\HandOut\HandOutItemTable::getEntity(),
					Join::on('this.CREATION_SOURCE_ENTITY_ID', 'ref.HAND_OUT_ID')
						->where('ref.USER_ID', $userId)
						->whereIn('ref.STATUS', [HandOutItemStatus::Issued->value, HandOutItemStatus::Failed->value])
						->where('ref.DELIVERED', true),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->registerRuntimeField(
				'HAND_OUT',
				new Reference(
					'HAND_OUT',
					Internal\HandOut\HandOutTable::getEntity(),
					Join::on('this.CREATION_SOURCE_ENTITY_ID', 'ref.ID'),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->where('CREATION_SOURCE_ENTITY_TYPE_ID', CreationSourceType::HAND_OUT->toInt())
			// the column above holds the CRM entity type for the other sources, and 2 is a deal there
			->where('CREATION_SOURCE_TYPE', CreationSourceType::HAND_OUT->toInt())
			->whereIn('STATUS', $documentStatuses)
		;
		$this->applySuccessfulPartialDocumentCondition($query, $userId);
		if ($filter !== null)
		{
			$this->applyGridFilter($query, $filter);
		}

		return $query;
	}

	private function applySuccessfulPartialDocumentCondition(Query $query, int $userId): void
	{
		$sqlHelper = Internal\HandOut\SourceTable::getEntity()->getConnection()->getSqlHelper();
		// saveDocumentResult writes normalized JSON: match the complete source/member success tuple.
		$pattern = $sqlHelper->getConcatFunction(
			"'%%\"'",
			$sqlHelper->castToChar('%s'),
			"'\":{\"state\":\"done\",\"memberId\":'",
			$sqlHelper->castToChar('%s'),
			"',\"error\":null}%%'",
		);
		$snapshots = Internal\HandOut\SourceTable::query()
			->setCustomBaseTableAlias('sign_partial_issued_source')
			->addSelect('ID')
			->registerRuntimeField('RECIPIENT', new Reference(
				'RECIPIENT',
				Internal\MemberTable::getEntity(),
				Join::on('this.SERVICE_DOCUMENT_ID', 'ref.DOCUMENT_ID')
					->where('ref.ENTITY_TYPE', Member\EntityType::USER)
					->where('ref.ENTITY_ID', $userId)
					->where('ref.PART', ServiceDocumentService::RECIPIENT_PARTY),
				['join_type' => Join::TYPE_INNER],
			))
			->registerRuntimeField('ISSUED_FILE', new Reference(
				'ISSUED_FILE',
				Internal\FileTable::getEntity(),
				Join::on('this.RECIPIENT.ID', 'ref.ENTITY_ID')
					->where('ref.ENTITY_TYPE_ID', EntityType::MEMBER)
					->where('ref.CODE', EntityFileCode::ISSUED)
					->where('ref.FILE_ID', '>', 0),
				['join_type' => Join::TYPE_INNER],
			))
			->where('HAND_OUT_ID', new SqlExpression('__SIGN_PARTIAL_HAND_OUT_ID__'))
			->where('SOURCE_DOCUMENT_ID', new SqlExpression('__SIGN_PARTIAL_SOURCE_ID__'))
			->where('SERVICE_DOCUMENT_ID', new SqlExpression('__SIGN_PARTIAL_DOCUMENT_ID__'))
			->whereExpr("__SIGN_PARTIAL_RESULTS__ LIKE {$pattern}", ['SOURCE_DOCUMENT_ID', 'RECIPIENT.ID'])
		;
		$expression = str_replace('%', '%%', $snapshots->getQuery());
		$arguments = [];
		$fields = [
			'__SIGN_PARTIAL_HAND_OUT_ID__' => 'CREATION_SOURCE_ENTITY_ID',
			'__SIGN_PARTIAL_SOURCE_ID__' => 'CREATED_FROM_DOCUMENT_ID',
			'__SIGN_PARTIAL_DOCUMENT_ID__' => 'ID',
			'__SIGN_PARTIAL_RESULTS__' => 'HAND_OUT_ITEM.DOCUMENT_RESULTS',
		];
		$expression = preg_replace_callback(
			'/__SIGN_PARTIAL_[A-Z_]+__/',
			static function (array $match) use ($fields, &$arguments): string {
				$arguments[] = $fields[$match[0]];

				return '%s';
			},
			$expression,
		);
		$query->where(Query::filter()->logic('or')
			->where('HAND_OUT_ITEM.STATUS', HandOutItemStatus::Issued->value)
			->where(Query::filter()
				->where('HAND_OUT_ITEM.STATUS', HandOutItemStatus::Failed->value)
				->whereExpr("EXISTS({$expression})", $arguments)
			)
		);
	}

	/**
	 * Residual conditions only: the query keeps reaching the documents through the positions of the
	 * user and the source index of the document table.
	 */
	private function applyGridFilter(Query $query, IssuedRecordGridFilter $filter): void
	{
		if ($filter->text !== '')
		{
			$query->whereLike('TITLE', "%{$filter->text}%");
		}

		if ($filter->dateIssuedFrom !== null)
		{
			$query->where('HAND_OUT_ITEM.DATE_ISSUED', '>=', $filter->dateIssuedFrom);
		}

		if ($filter->dateIssuedTo !== null)
		{
			$query->where('HAND_OUT_ITEM.DATE_ISSUED', '<=', $filter->dateIssuedTo);
		}

		if ($filter->issuedByIds !== [])
		{
			$query->whereIn('HAND_OUT.CREATED_BY', $filter->issuedByIds);
		}

		if ($filter->representativeIds !== [])
		{
			$query->whereIn('REPRESENTATIVE_ID', $filter->representativeIds);
		}

		if ($filter->companyIds !== [])
		{
			$companyQuery = Internal\MemberTable::query()
				->setCustomBaseTableAlias('sign_issued_record_company')
				->addSelect('ID')
				->where('DOCUMENT_ID', new SqlExpression('%s'))
				->where('ENTITY_TYPE', Member\EntityType::COMPANY)
				->whereIn('ENTITY_ID', $filter->companyIds)
			;
			$query->whereExpr("EXISTS({$companyQuery->getQuery()})", ['ID']);
		}
	}

	/**
	 * @param list<int> $documentIds
	 * @return array<int, int> member identifier by document identifier
	 */
	private function listSnapshotMemberIds(array $documentIds, int $userId): array
	{
		if ($documentIds === [])
		{
			return [];
		}

		$rows = Internal\MemberTable::query()
			->setSelect(['ID', 'DOCUMENT_ID'])
			->registerRuntimeField(
				'ISSUED_FILE',
				new Reference(
					'ISSUED_FILE',
					Internal\FileTable::getEntity(),
					Join::on('this.ID', 'ref.ENTITY_ID')
						->where('ref.ENTITY_TYPE_ID', EntityType::MEMBER)
						->where('ref.CODE', EntityFileCode::ISSUED),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->whereIn('DOCUMENT_ID', $documentIds)
			->where('ENTITY_TYPE', Member\EntityType::USER)
			->where('ENTITY_ID', $userId)
			->where('PART', ServiceDocumentService::RECIPIENT_PARTY)
			->addOrder('ID', 'DESC')
			->fetchAll()
		;

		$memberIds = [];
		foreach ($rows as $row)
		{
			$documentId = (int)$row['DOCUMENT_ID'];
			if (!isset($memberIds[$documentId]))
			{
				$memberIds[$documentId] = (int)$row['ID'];
			}
		}

		return $memberIds;
	}
}
