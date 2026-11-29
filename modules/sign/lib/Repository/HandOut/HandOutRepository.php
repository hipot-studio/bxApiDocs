<?php

namespace Bitrix\Sign\Repository\HandOut;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
use Bitrix\Sign\Internal;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutCollection;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Item\HandOut\HandOutItemCollection;
use Bitrix\Sign\Type\DateTime;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\FailureReason;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\HandOut\HandOutStatus;

/**
 * Storage of the hand-out operations together with their positions: a position has no life of its own
 * outside the operation it belongs to. The aggregate transaction belongs to the caller. A narrow
 * savepoint around the hand-out row keeps a unique-key race recoverable on PostgreSQL without taking
 * ownership of the aggregate transaction.
 */
class HandOutRepository
{
	/** the separator of the delivery methods inside their column, absent from the stored values */
	private const DELIVERY_METHOD_SEPARATOR = ',';
	private const MAX_DOCUMENT_RESULTS = 100;
	private const MAX_DOCUMENT_RESULT_ERROR_LENGTH = 255;
	private const MAX_DOCUMENT_RESULTS_SERIALIZED_BYTES = 60000;
	private const ERROR_INVALID_DOCUMENT_RESULT = 'HAND_OUT_DOCUMENT_RESULT_INVALID';
	private const ERROR_DOCUMENT_RESULTS_LIMIT = 'HAND_OUT_DOCUMENT_RESULTS_LIMIT';
	private const ERROR_DOCUMENT_RESULT_WRITE_FAILED = 'HAND_OUT_DOCUMENT_RESULT_WRITE_FAILED';
	private const DELIVERY_CANDIDATE_BATCH_SIZE = 100;

	/**
	 * Writes the operation together with one waiting position per given recipient. The composition is
	 * known at this moment and never grows later, so the number of recipients is the number of positions
	 * written and is taken from them, not from the caller.
	 *
	 * @param int[] $userIds
	 */
	public function add(HandOut $handOut, array $userIds): Result
	{
		$result = new Result();
		if ($handOut->wizardOperationId !== null)
		{
			$existingId = $this->findIdByWizardOperationId($handOut->wizardOperationId);
			if ($existingId !== null)
			{
				$handOut->id = $existingId;

				return $result;
			}
		}

		$userIds = $this->filterIds($userIds);
		if ($userIds === [])
		{
			return $result->addError(new Error('Hand-out operation without recipients'));
		}

		$handOut->recipientCount = count($userIds);
		try
		{
			$handOutResult = $this->addHandOutRowWithConflictIsolation($handOut);
		}
		catch (DuplicateEntryException $exception)
		{
			$existingId = $handOut->wizardOperationId === null
				? null
				: $this->findIdByWizardOperationId($handOut->wizardOperationId);
			if ($existingId === null)
			{
				throw $exception;
			}

			$handOut->id = $existingId;

			return $result;
		}
		if (!$handOutResult->isSuccess())
		{
			return $handOutResult;
		}

		$handOut->id = (int)$handOutResult->getId();

		// one statement for the whole selection: a hand-out is as often a whole department as one person
		$itemsResult = Internal\HandOut\HandOutItemTable::addMulti(
			array_map(
				static fn(int $userId): array => [
					'HAND_OUT_ID' => $handOut->id,
					'USER_ID' => $userId,
					'STATUS' => HandOutItemStatus::Waiting->value,
					'DELIVERED' => false,
				],
				$userIds,
			),
			true,
		);

		return $itemsResult->isSuccess() ? $result : $itemsResult;
	}

	public function getIdByWizardOperationId(int $wizardOperationId): ?int
	{
		return $this->findIdByWizardOperationId($wizardOperationId);
	}

	protected function findIdByWizardOperationId(int $wizardOperationId): ?int
	{
		$existing = Internal\HandOut\HandOutTable::query()
			->setSelect(['ID'])
			->where('WIZARD_OPERATION_ID', $wizardOperationId)
			->setLimit(1)
			->fetch()
		;

		return $existing ? (int)$existing['ID'] : null;
	}

	protected function addHandOutRowWithConflictIsolation(HandOut $handOut): AddResult
	{
		$connection = Application::getConnection();
		if ($connection->getType() !== 'pgsql')
		{
			return $this->addHandOutRow($handOut);
		}

		$connection->startTransaction();
		try
		{
			$result = $this->addHandOutRow($handOut);
			$connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	protected function addHandOutRow(HandOut $handOut): AddResult
	{
		return Internal\HandOut\HandOutTable::add([
			'CREATED_BY' => $handOut->createdById,
			'TEMPLATE_IDS' => $handOut->templateIds,
			'DOCUMENT_IDS' => $handOut->documentIds,
			'WIZARD_OPERATION_ID' => $handOut->wizardOperationId,
			'DELIVERY_METHODS' => $this->packDeliveryMethods($handOut->deliveryMethods),
			'RECIPIENT_COUNT' => $handOut->recipientCount,
			'DOCUMENT_COUNT' => $handOut->documentCount,
			'STATUS' => $handOut->status->value,
			'QUEUED_AT' => $handOut->queuedAt,
			'EXPIRES_AT' => $handOut->expiresAt,
			'SUMMARY_DELIVERED' => false,
			'ARCHIVE_STATUS' => in_array(DeliveryMethod::Archive, $handOut->deliveryMethods, true)
				? ArchiveStatus::Pending->value
				: null
			,
			'ARCHIVE_ATTEMPT_COUNT' => 0,
		]);
	}

	public function getById(int $handOutId): ?HandOut
	{
		if ($handOutId < 1)
		{
			return null;
		}

		$row = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->where('ID', $handOutId)
			->fetch()
		;

		return $row ? $this->extractHandOutFromRow($row) : null;
	}

	/**
	 * @param int[] $ids
	 */
	public function listByIds(array $ids): HandOutCollection
	{
		$ids = $this->filterIds($ids);
		if ($ids === [])
		{
			return HandOutCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->whereIn('ID', $ids)
			->addOrder('ID')
			->fetchAll()
		;

		return HandOutCollection::fromArray(array_map($this->extractHandOutFromRow(...), $rows));
	}

	/**
	 * Operations of one person, the newest queued first - the order the list of hand-outs shows them
	 * in. Taken by the cursor of that order and not by an offset: an offset reads and throws away
	 * everything in front of the page, so the history of a personnel officer would be walked from its
	 * first row on every page of it.
	 *
	 * The cursor is the pair the order is made of - the moment of the queueing, which the index over
	 * the author leads with, and the identifier behind it, which tells apart two operations queued
	 * within the same second.
	 */
	public function listByCreatedBy(
		int $createdById,
		int $limit,
		?DateTime $beforeQueuedAt = null,
		int $beforeId = 0,
	): HandOutCollection
	{
		if ($createdById < 1 || $limit < 1)
		{
			return HandOutCollection::emptyList();
		}

		$query = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->where('CREATED_BY', $createdById)
			->addOrder('QUEUED_AT', 'DESC')
			->addOrder('ID', 'DESC')
			->setLimit($limit)
		;
		if ($beforeQueuedAt !== null)
		{
			$query->where(
				Query::filter()
					->logic('or')
					->where('QUEUED_AT', '<', $beforeQueuedAt)
					->where(
						Query::filter()
							->where('QUEUED_AT', $beforeQueuedAt)
							->where('ID', '<', $beforeId)
						,
					)
				,
			);
		}

		return HandOutCollection::fromArray(array_map($this->extractHandOutFromRow(...), $query->fetchAll()));
	}

	/**
	 * One position of an operation, addressed on its own: the link to the kit of a recipient names the
	 * position and nothing else, so the operation behind it is read only afterwards.
	 */
	public function getItemById(int $itemId): ?HandOutItem
	{
		if ($itemId < 1)
		{
			return null;
		}

		$row = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('ID', $itemId)
			->fetch()
		;

		return $row ? $this->extractHandOutItemFromRow($row) : null;
	}

	/**
	 * The composition of one operation, in the order it was written.
	 */
	public function listItems(int $handOutId): HandOutItemCollection
	{
		if ($handOutId < 1)
		{
			return HandOutItemCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('HAND_OUT_ID', $handOutId)
			->addOrder('ID')
			->fetchAll()
		;

		return HandOutItemCollection::fromArray(array_map($this->extractHandOutItemFromRow(...), $rows));
	}

	/**
	 * Positions selected inside one operation. Both constraints are applied by the same query so an
	 * identifier copied from a neighbouring operation never crosses the operation boundary.
	 *
	 * @param int[] $itemIds
	 */
	public function listItemsByIds(int $handOutId, array $itemIds): HandOutItemCollection
	{
		$itemIds = $this->filterIds($itemIds);
		if ($handOutId < 1 || $itemIds === [])
		{
			return HandOutItemCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('HAND_OUT_ID', $handOutId)
			->whereIn('ID', $itemIds)
			->addOrder('ID')
			->fetchAll()
		;

		return HandOutItemCollection::fromArray(array_map($this->extractHandOutItemFromRow(...), $rows));
	}

	/**
	 * A page of the composition, taken by the cursor of the primary key and in the same order the whole
	 * composition is read in. A hand-out to a department is read page by page: the composition of one
	 * operation is as large as the group it was started for.
	 */
	public function listItemsPage(int $handOutId, int $limit, int $afterId = 0): HandOutItemCollection
	{
		if ($handOutId < 1 || $limit < 1 || $afterId < 0)
		{
			return HandOutItemCollection::emptyList();
		}

		$query = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('HAND_OUT_ID', $handOutId)
			->addOrder('ID')
			->setLimit($limit)
		;
		if ($afterId > 0)
		{
			$query->where('ID', '>', $afterId);
		}

		return HandOutItemCollection::fromArray(array_map($this->extractHandOutItemFromRow(...), $query->fetchAll()));
	}

	/**
	 * A numbered page for the result grid. Unlike the cursor reading used by the queue while it creates
	 * service documents, this page may be opened directly and therefore uses an offset.
	 */
	public function listItemsPageByNumber(int $handOutId, int $page, int $pageSize): HandOutItemCollection
	{
		if ($handOutId < 1 || $page < 1 || $pageSize < 1)
		{
			return HandOutItemCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('HAND_OUT_ID', $handOutId)
			->addOrder('ID')
			->setOffset(($page - 1) * $pageSize)
			->setLimit($pageSize)
			->fetchAll()
		;

		return HandOutItemCollection::fromArray(array_map($this->extractHandOutItemFromRow(...), $rows));
	}

	/**
	 * The positions of one employee, the newest first and taken by the cursor of the primary key. Relies
	 * on the index over the recipient and the primary key - the order below is the order of that index,
	 * so a page is read and not sorted. The personal list of handed-out documents is read from here and
	 * not from the query of the grid, which cuts off the members a hand-out leaves waiting.
	 *
	 * @param list<HandOutItemStatus> $statuses states of interest, all of them when empty
	 * @param bool|null $delivered delivery mark of interest, both values when null
	 */
	public function listItemsByUser(
		int $userId,
		int $limit,
		int $beforeId = 0,
		array $statuses = [],
		?bool $delivered = null,
	): HandOutItemCollection
	{
		if ($userId < 1 || $limit < 1 || $beforeId < 0)
		{
			return HandOutItemCollection::emptyList();
		}

		$query = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->addOrder('ID', 'DESC')
			->setLimit($limit)
		;
		if ($beforeId > 0)
		{
			$query->where('ID', '<', $beforeId);
		}

		if ($statuses !== [])
		{
			$query->whereIn('STATUS', array_map(
				static fn(HandOutItemStatus $status): string => $status->value,
				$statuses,
			));
		}
		if ($delivered !== null)
		{
			$query->where('DELIVERED', $delivered);
		}

		return HandOutItemCollection::fromArray(array_map($this->extractHandOutItemFromRow(...), $query->fetchAll()));
	}

	/**
	 * How the positions of the operation are spread over the states. Counted by the database: the summary
	 * of an operation is shown next to a page of its composition, and the whole composition must not be
	 * read to add up four numbers.
	 *
	 * @return array<string, int> the number of positions, by the stored value of the state
	 */
	public function countItemsByStatus(int $handOutId): array
	{
		if ($handOutId < 1)
		{
			return [];
		}

		$rows = Internal\HandOut\HandOutItemTable::query()
			->addSelect('STATUS')
			->addSelect(new ExpressionField('CNT', 'COUNT(%s)', 'ID'))
			->where('HAND_OUT_ID', $handOutId)
			->addGroup('STATUS')
			->fetchAll()
		;

		$counts = [];
		foreach ($rows as $row)
		{
			$counts[(string)$row['STATUS']] = (int)$row['CNT'];
		}

		return $counts;
	}

	public function countDeliveredItems(int $handOutId): int
	{
		if ($handOutId < 1)
		{
			return 0;
		}

		return Internal\HandOut\HandOutItemTable::query()
			->where('HAND_OUT_ID', $handOutId)
			->where('DELIVERED', true)
			->queryCountTotal()
		;
	}

	/**
	 * When the last position of the operation was issued. The operation carries no moment of its own: it
	 * ends when its positions do, so the date of the hand-out is the date of its last issue.
	 *
	 * Taken as a maximum and not as the first row of a descending order: the index over the operation
	 * carries its positions in the order of the primary key, so an order by the date of the issue would
	 * sort the whole composition on every read of a page of it.
	 */
	public function getLastIssuedAt(int $handOutId): ?DateTime
	{
		if ($handOutId < 1)
		{
			return null;
		}

		$row = Internal\HandOut\HandOutItemTable::query()
			->addSelect(new ExpressionField(
				'LAST_ISSUED_AT',
				'MAX(%s)',
				'DATE_ISSUED',
				['data_type' => 'datetime'],
			))
			->where('HAND_OUT_ID', $handOutId)
			->fetch()
		;

		return $row ? DateTime::createFromMainDateTimeOrNull($row['LAST_ISSUED_AT']) : null;
	}

	/**
	 * A batch of positions waiting for their turn, taken by the cursor of the primary key. Relies on the
	 * index over the state and the identifier: the queue is read on every step of the agent, so a full
	 * scan of the accumulated history is not affordable.
	 */
	public function listUnprocessedItems(int $limit, int $afterId = 0): HandOutItemCollection
	{
		if ($limit < 1 || $afterId < 0)
		{
			return HandOutItemCollection::emptyList();
		}

		$query = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('STATUS', HandOutItemStatus::Waiting->value)
			->addOrder('ID')
			->setLimit($limit)
		;
		if ($afterId > 0)
		{
			$query->where('ID', '>', $afterId);
		}

		return HandOutItemCollection::fromArray(array_map($this->extractHandOutItemFromRow(...), $query->fetchAll()));
	}

	/**
	 * Whether anything of the operation is still waiting. Asked after every batch of the pass, where the
	 * answer decides only whether the operation is over: a count would walk every waiting position of a
	 * hand-out to a department to say that it is not zero.
	 */
	public function hasUnprocessedItems(int $handOutId): bool
	{
		if ($handOutId < 1)
		{
			return false;
		}

		return (bool)Internal\HandOut\HandOutItemTable::query()
			->setSelect(['ID'])
			->where('HAND_OUT_ID', $handOutId)
			->where('STATUS', HandOutItemStatus::Waiting->value)
			->setLimit(1)
			->fetch()
		;
	}

	/**
	 * How many positions of the operation are still waiting. Asked where the number itself is the
	 * answer - how many the term of the operation took away from their recipients; a caller that only
	 * has to know whether anything waits asks `hasUnprocessedItems()`.
	 */
	public function countUnprocessedItems(int $handOutId): int
	{
		if ($handOutId < 1)
		{
			return 0;
		}

		return (int)Internal\HandOut\HandOutItemTable::query()
			->addSelect('ID')
			->where('HAND_OUT_ID', $handOutId)
			->where('STATUS', HandOutItemStatus::Waiting->value)
			->queryCountTotal()
		;
	}

	/**
	 * Whether the queue still owes positions older than the oldest one of this operation. The queue is
	 * one for the whole portal and is served oldest first, so an operation with older positions in front
	 * of it has not had its turn yet, however long it has been standing in the queue.
	 */
	public function hasWaitingItemsBefore(int $handOutId): bool
	{
		if ($handOutId < 1)
		{
			return false;
		}

		$firstWaiting = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['ID'])
			->where('HAND_OUT_ID', $handOutId)
			->where('STATUS', HandOutItemStatus::Waiting->value)
			->addOrder('ID')
			->setLimit(1)
			->fetch()
		;
		if (!$firstWaiting)
		{
			return false;
		}

		$older = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['ID'])
			->where('STATUS', HandOutItemStatus::Waiting->value)
			->where('ID', '<', (int)$firstWaiting['ID'])
			->setLimit(1)
			->fetch()
		;

		return (bool)$older;
	}

	/**
	 * Positions of the operation that hold their snapshots but whose card has not reached the recipient.
	 *
	 * Read per operation and never over the queue as a whole: a position stays `issued` for as long as it
	 * exists, so a selection over the state alone would walk the whole handed-out history of the portal to
	 * find the few undelivered ones in it. The index over the operation carries the state and the mark of
	 * the delivery behind it, so the usual answer - nothing is owed here - is given by the index alone and
	 * not by reading the whole composition.
	 *
	 * @param DateTime|null $issuedAfter the earliest issue whose card is still worth offering again; the
	 *                                   whole composition when it is not given
	 */
	public function listUndeliveredItems(
		int $handOutId,
		int $limit,
		?DateTime $issuedAfter = null,
	): HandOutItemCollection
	{
		if ($handOutId < 1 || $limit < 1)
		{
			return HandOutItemCollection::emptyList();
		}

		$items = [];
		$afterId = 0;
		do
		{
			$candidates = $this->listDeliveryCandidates($handOutId, $issuedAfter, $afterId);
			foreach ($candidates as $candidate)
			{
				$afterId = $candidate->getId();
				if ($this->canDeliverItem($candidate))
				{
					$items[] = $candidate;
				}
				if (count($items) >= $limit)
				{
					break 2;
				}
			}
		}
		while (count($candidates) === self::DELIVERY_CANDIDATE_BATCH_SIZE);

		return HandOutItemCollection::fromArray($items);
	}

	/**
	 * Whether anything of the operation is still owed a card. Asked where the answer only decides whether
	 * the operation may be closed, so one row is enough.
	 *
	 * @param DateTime|null $issuedAfter the earliest issue whose card is still worth waiting for; a
	 *                                   position older than that owes nothing any more and holds the
	 *                                   operation open no longer
	 */
	public function hasUndeliveredItems(int $handOutId, ?DateTime $issuedAfter = null): bool
	{
		if ($handOutId < 1)
		{
			return false;
		}

		return $this->listUndeliveredItems($handOutId, 1, $issuedAfter)->toArray() !== [];
	}

	/**
	 * How many recipients hold their snapshots without having been told about them. The summary of the
	 * operation names the number, so here it is counted and not answered as a yes or a no.
	 *
	 * Counted over the whole composition and not over the window the repeats are offered in: a card the
	 * queue has stopped offering is still a card that never reached its recipient, and the summary owes
	 * the initiator that number.
	 */
	public function countUndeliveredItems(int $handOutId): int
	{
		if ($handOutId < 1)
		{
			return 0;
		}

		$issuedCount = (int)Internal\HandOut\HandOutItemTable::query()
			->addSelect('ID')
			->where('HAND_OUT_ID', $handOutId)
			->where('STATUS', HandOutItemStatus::Issued->value)
			->where('DELIVERED', false)
			->queryCountTotal()
		;

		return $issuedCount + $this->countUndeliveredPartialItems($handOutId);
	}

	public function countUndeliveredPartialItems(int $handOutId): int
	{
		if ($handOutId < 1)
		{
			return 0;
		}

		$count = 0;
		$afterId = 0;
		do
		{
			$candidates = $this->listDeliveryCandidates(
				$handOutId,
				null,
				$afterId,
				[HandOutItemStatus::Failed],
			);
			foreach ($candidates as $candidate)
			{
				$afterId = $candidate->getId();
				if ($candidate->hasSuccessfulDocumentResult())
				{
					$count++;
				}
			}
		}
		while (count($candidates) === self::DELIVERY_CANDIDATE_BATCH_SIZE);

		return $count;
	}

	/**
	 * @param list<HandOutItemStatus> $statuses
	 * @return list<HandOutItem>
	 */
	private function listDeliveryCandidates(
		int $handOutId,
		?DateTime $issuedAfter,
		int $afterId,
		array $statuses = [HandOutItemStatus::Issued, HandOutItemStatus::Failed],
	): array
	{
		$query = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['*'])
			->where('HAND_OUT_ID', $handOutId)
			->whereIn('STATUS', array_map(static fn(HandOutItemStatus $status): string => $status->value, $statuses))
			->where('DELIVERED', false)
			->where('ID', '>', $afterId)
			->addOrder('ID')
			->setLimit(self::DELIVERY_CANDIDATE_BATCH_SIZE)
		;
		if ($issuedAfter !== null)
		{
			$query->where('DATE_ISSUED', '>', $issuedAfter);
		}

		return array_map($this->extractHandOutItemFromRow(...), $query->fetchAll());
	}

	private function canDeliverItem(HandOutItem $item): bool
	{
		return $item->status === HandOutItemStatus::Issued
			|| ($item->status === HandOutItemStatus::Failed && $item->hasSuccessfulDocumentResult());
	}

	/**
	 * Operations still standing in the queue, the ones closest to the end of their term first. Ordered the
	 * way listExpired() is and for the same reason: the index over the state and the term carries that
	 * order, and the operation nearest to its deadline is the one a pass should reach first.
	 */
	public function listQueued(int $limit): HandOutCollection
	{
		if ($limit < 1)
		{
			return HandOutCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->where('STATUS', HandOutStatus::Queued->value)
			->addOrder('EXPIRES_AT')
			->setLimit($limit)
			->fetchAll()
		;

		return HandOutCollection::fromArray(array_map($this->extractHandOutFromRow(...), $rows));
	}

	/**
	 * Archives waiting for their own background worker, oldest operation first. A stale build is offered
	 * again here and then claimed atomically by claimArchiveBuild(). Expired operations are left to the
	 * issuing queue, which closes them before it serves more positions.
	 */
	public function listArchivesToBuild(
		int $limit,
		DateTime $moment,
		DateTime $staleBefore,
	): HandOutCollection
	{
		if ($limit < 1)
		{
			return HandOutCollection::emptyList();
		}

		$archiveFilter = Query::filter()
			->logic('or')
			->where('ARCHIVE_STATUS', ArchiveStatus::Pending->value)
			->where(
				Query::filter()
					->where('ARCHIVE_STATUS', ArchiveStatus::Building->value)
					->where('ARCHIVE_STARTED_AT', '<', $staleBefore)
				,
			)
		;
		$operationsWithWaitingItems = Internal\HandOut\HandOutItemTable::query()
			->setSelect(['HAND_OUT_ID'])
			->where('STATUS', HandOutItemStatus::Waiting->value)
		;
		$rows = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->where('STATUS', HandOutStatus::Queued->value)
			->where('EXPIRES_AT', '>', $moment)
			->where($archiveFilter)
			->whereNotIn('ID', $operationsWithWaitingItems)
			->addOrder('EXPIRES_AT')
			->addOrder('ID')
			->setLimit($limit)
			->fetchAll()
		;

		return HandOutCollection::fromArray(array_map($this->extractHandOutFromRow(...), $rows));
	}

	/**
	 * Operations whose waiting term has run out while they were not finished yet. Ordered by the term and
	 * not by the identifier: the index over the state and the term gives that order for free, while any
	 * other one is a sort over the whole set of the outdated before the limit is applied.
	 */
	public function listExpired(DateTime $moment, int $limit): HandOutCollection
	{
		if ($limit < 1)
		{
			return HandOutCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->whereIn('STATUS', array_map(
				static fn(HandOutStatus $status): string => $status->value,
				HandOutStatus::getUnfinished(),
			))
			->where('EXPIRES_AT', '<', $moment)
			->addOrder('EXPIRES_AT')
			->setLimit($limit)
			->fetchAll()
		;

		return HandOutCollection::fromArray(array_map($this->extractHandOutFromRow(...), $rows));
	}

	/**
	 * The end of an operation: the state it finished in and the moment it finished. The moment is what
	 * the repeats of the summary are bounded by, so it is written together with the state and never
	 * after it - an operation closed without one would owe a summary nothing ever offers again.
	 */
	public function close(int $handOutId, HandOutStatus $status, DateTime $closedAt): Result
	{
		return Internal\HandOut\HandOutTable::update($handOutId, [
			'STATUS' => $status->value,
			'CLOSED_AT' => $closedAt,
		]);
	}

	/**
	 * The mark that takes the operation out of the sweep of the summaries. Written after the summary
	 * really went out, the way the mark of a position follows its card.
	 */
	public function markSummaryDelivered(int $handOutId): Result
	{
		return Internal\HandOut\HandOutTable::update($handOutId, [
			'SUMMARY_DELIVERED' => true,
		]);
	}

	/**
	 * Operations that closed without their initiator having been told, the ones closest to the end of
	 * their window first. Read over the mark and the moment of the closing, which is the order of the
	 * index behind them: an operation whose summary went out is what the table is almost entirely made
	 * of, and the usual answer - nothing is owed - costs one look at that index.
	 *
	 * An operation still standing in the queue carries no moment of closing, so the bound below leaves
	 * it out without a word about its state.
	 *
	 * @param DateTime $closedAfter the earliest closing whose summary is still worth offering again
	 */
	public function listUndeliveredSummaries(int $limit, DateTime $closedAfter): HandOutCollection
	{
		if ($limit < 1)
		{
			return HandOutCollection::emptyList();
		}

		$rows = Internal\HandOut\HandOutTable::query()
			->setSelect(['*'])
			->where('SUMMARY_DELIVERED', false)
			->where('CLOSED_AT', '>', $closedAfter)
			->addOrder('CLOSED_AT')
			->setLimit($limit)
			->fetchAll()
		;

		return HandOutCollection::fromArray(array_map($this->extractHandOutFromRow(...), $rows));
	}

	public function updateExpiresAt(int $handOutId, DateTime $expiresAt): Result
	{
		return Internal\HandOut\HandOutTable::update($handOutId, [
			'EXPIRES_AT' => $expiresAt,
		]);
	}

	public function claimArchiveBuild(
		int $handOutId,
		DateTime $startedAt,
		DateTime $staleBefore,
		?int $attemptCount = null,
	): bool
	{
		if ($handOutId < 1)
		{
			return false;
		}

		$fields = [
			'ARCHIVE_STATUS' => ArchiveStatus::Building->value,
			'ARCHIVE_STARTED_AT' => $startedAt,
			'ARCHIVE_FILE_ID' => null,
		];
		if ($attemptCount !== null)
		{
			$fields['ARCHIVE_ATTEMPT_COUNT'] = max(0, $attemptCount);
		}

		return $this->updateArchiveByFilter(
			[
				'=ID' => $handOutId,
				[
					'LOGIC' => 'OR',
					['=ARCHIVE_STATUS' => ArchiveStatus::Pending->value],
					[
						'=ARCHIVE_STATUS' => ArchiveStatus::Building->value,
						'<ARCHIVE_STARTED_AT' => $staleBefore,
					],
				],
			],
			$fields,
		);
	}

	public function markArchiveReady(int $handOutId, int $fileId): Result
	{
		if ($handOutId < 1 || $fileId < 1)
		{
			return (new Result())->addError(new Error('Invalid hand-out archive'));
		}

		return $this->archiveTransitionResult($this->updateArchiveByFilter(
			[
				'=ID' => $handOutId,
				'=ARCHIVE_STATUS' => ArchiveStatus::Building->value,
			],
			[
				'ARCHIVE_STATUS' => ArchiveStatus::Ready->value,
				'ARCHIVE_FILE_ID' => $fileId,
			],
		));
	}

	public function releaseArchiveBuild(int $handOutId): Result
	{
		if ($handOutId < 1)
		{
			return (new Result())->addError(new Error('Invalid hand-out archive'));
		}

		return $this->archiveTransitionResult($this->updateArchiveByFilter(
			[
				'=ID' => $handOutId,
				'=ARCHIVE_STATUS' => ArchiveStatus::Building->value,
			],
			[
				'ARCHIVE_STATUS' => ArchiveStatus::Pending->value,
				'ARCHIVE_STARTED_AT' => null,
				'ARCHIVE_FILE_ID' => null,
			],
		));
	}

	public function markArchiveFailed(int $handOutId): Result
	{
		if ($handOutId < 1)
		{
			return (new Result())->addError(new Error('Invalid hand-out archive'));
		}

		return $this->archiveTransitionResult($this->updateArchiveByFilter(
			[
				'=ID' => $handOutId,
				'@ARCHIVE_STATUS' => [ArchiveStatus::Pending->value, ArchiveStatus::Building->value],
			],
			[
				'ARCHIVE_STATUS' => ArchiveStatus::Failed->value,
				'ARCHIVE_FILE_ID' => null,
			],
		));
	}

	/**
	 * Closes every position of the operation that is still waiting, in one statement. The composition of
	 * an operation is as large as the group it was started for, and the pass that meets an outdated
	 * operation is the one that can least afford a statement per position - and a read of the whole
	 * composition before them.
	 *
	 * No handler is declared on the positions, so going around the events of the ORM changes nothing
	 * here. The number of the closed is counted before the statement: the queue closes the positions
	 * under the named lock of its agent, so nothing serves them in between.
	 *
	 * @return int positions the call closed
	 */
	public function expireWaitingItems(int $handOutId, string $details): int
	{
		if ($handOutId < 1)
		{
			return 0;
		}

		$closed = $this->countUnprocessedItems($handOutId);
		if ($closed === 0)
		{
			return 0;
		}

		Internal\HandOut\HandOutItemTable::updateByFilter(
			[
				'=HAND_OUT_ID' => $handOutId,
				'=STATUS' => HandOutItemStatus::Waiting->value,
			],
			[
				'STATUS' => HandOutItemStatus::Failed->value,
				'FAILURE_REASON' => FailureReason::Expired->value,
				'FAILURE_DETAILS' => $details,
			],
		);

		return $closed;
	}

	/**
	 * Writes back what the step of the position gave it: the reached state, the reason it did not reach
	 * the snapshot, the moment of the issue and whether the documents have been delivered.
	 */
	public function updateItem(HandOutItem $item): Result
	{
		if ($item->id === null)
		{
			return (new Result())->addError(new Error('Hand-out position is not saved yet'));
		}

		return Internal\HandOut\HandOutItemTable::update($item->id, [
			'STATUS' => $item->status->value,
			'FAILURE_REASON' => $item->failureReason?->value,
			'FAILURE_DETAILS' => $item->failureDetails,
			'DATE_ISSUED' => $item->dateIssued,
			'DELIVERED' => $item->delivered,
		]);
	}

	/**
	 * Persists the terminal result of one source document before processing the next one. A stored result
	 * is immutable: retrying the same pair is successful but does not replace its first outcome.
	 *
	 * @param array{state: string, memberId: ?int, error: ?string} $documentResult
	 */
	public function saveDocumentResult(
		HandOutItem $item,
		int $sourceDocumentId,
		array $documentResult,
	): Result
	{
		if ($item->id === null)
		{
			return (new Result())->addError(new Error('Hand-out position is not saved yet'));
		}
		if ($sourceDocumentId < 1)
		{
			return (new Result())->addError(new Error(
				'Invalid source document identifier',
				self::ERROR_INVALID_DOCUMENT_RESULT,
			));
		}
		$normalizedResult = [
			'state' => $documentResult['state'] ?? null,
			'memberId' => $documentResult['memberId'] ?? null,
			'error' => $documentResult['error'] ?? null,
		];
		$validationError = $this->validateDocumentResults([$sourceDocumentId => $normalizedResult]);
		if ($validationError !== null)
		{
			return (new Result())->addError($validationError);
		}

		$connection = Internal\HandOut\HandOutItemTable::getEntity()->getConnection();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;
			$documentResults = $this->lockHandOutItemDocumentResults($connection, $item->id);
			if ($documentResults === null)
			{
				$connection->commitTransaction();
				$transactionStarted = false;

				return (new Result())->addError(new Error(
					'Hand-out position was not found',
					self::ERROR_DOCUMENT_RESULT_WRITE_FAILED,
				));
			}

			if (isset($documentResults[$sourceDocumentId]))
			{
				$connection->commitTransaction();
				$transactionStarted = false;
				$item->documentResults = $documentResults;

				return new Result();
			}

			$documentResults[$sourceDocumentId] = $normalizedResult;
			$validationError = $this->validateDocumentResults($documentResults);
			if ($validationError !== null)
			{
				$connection->commitTransaction();
				$transactionStarted = false;

				return (new Result())->addError($validationError);
			}

			$result = Internal\HandOut\HandOutItemTable::update($item->id, [
				'DOCUMENT_RESULTS' => $documentResults,
			]);
			if (!$result->isSuccess())
			{
				$this->rollbackDocumentResultTransaction($connection);
				$transactionStarted = false;

				return $result;
			}

			$connection->commitTransaction();
			$transactionStarted = false;
			$item->documentResults = $documentResults;

			return $result;
		}
		catch (\Throwable)
		{
			if ($transactionStarted)
			{
				$this->rollbackDocumentResultTransaction($connection);
			}

			return (new Result())->addError(new Error(
				'Unable to save document result',
				self::ERROR_DOCUMENT_RESULT_WRITE_FAILED,
			));
		}
	}

	/**
	 * @param list<DeliveryMethod> $deliveryMethods
	 */
	private function packDeliveryMethods(array $deliveryMethods): string
	{
		$values = array_values(array_unique(array_map(
			static fn(DeliveryMethod $method): string => $method->value,
			$deliveryMethods,
		)));

		return implode(self::DELIVERY_METHOD_SEPARATOR, $values);
	}

	/**
	 * @return list<DeliveryMethod>
	 */
	private function unpackDeliveryMethods(string $stored): array
	{
		$methods = [];
		foreach (explode(self::DELIVERY_METHOD_SEPARATOR, $stored) as $value)
		{
			$method = DeliveryMethod::tryFrom($value);
			if ($method !== null)
			{
				$methods[] = $method;
			}
		}

		return $methods;
	}

	/**
	 * @param int[] $ids
	 *
	 * @return list<int>
	 */
	private function filterIds(array $ids): array
	{
		return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
	}

	/**
	 * @param array<mixed> $documentResults
	 */
	private function validateDocumentResults(array $documentResults): ?Error
	{
		if (count($documentResults) > self::MAX_DOCUMENT_RESULTS)
		{
			return new Error('Too many document results', self::ERROR_DOCUMENT_RESULTS_LIMIT);
		}

		foreach ($documentResults as $sourceDocumentId => $documentResult)
		{
			if (!is_int($sourceDocumentId) || $sourceDocumentId < 1 || !is_array($documentResult))
			{
				return new Error('Invalid document result', self::ERROR_INVALID_DOCUMENT_RESULT);
			}
			$keys = array_keys($documentResult);
			sort($keys);
			if ($keys !== ['error', 'memberId', 'state'])
			{
				return new Error('Invalid document result', self::ERROR_INVALID_DOCUMENT_RESULT);
			}

			$state = $documentResult['state'];
			$memberId = $documentResult['memberId'];
			$error = $documentResult['error'];
			if (
				!is_string($state)
				|| !in_array($state, [
					HandOutItem::DOCUMENT_RESULT_STATE_DONE,
					HandOutItem::DOCUMENT_RESULT_STATE_ERROR,
				], true)
				|| ($memberId !== null && (!is_int($memberId) || $memberId < 1))
				|| ($error !== null && (!is_string($error) || mb_strlen($error) > self::MAX_DOCUMENT_RESULT_ERROR_LENGTH))
				|| ($state === HandOutItem::DOCUMENT_RESULT_STATE_DONE && ($memberId === null || $error !== null))
			)
			{
				return new Error('Invalid document result', self::ERROR_INVALID_DOCUMENT_RESULT);
			}
		}
		try
		{
			$serializedLength = strlen(Json::encode($documentResults, 0));
		}
		catch (\Throwable)
		{
			return new Error('Invalid document result', self::ERROR_INVALID_DOCUMENT_RESULT);
		}
		if ($serializedLength > self::MAX_DOCUMENT_RESULTS_SERIALIZED_BYTES)
		{
			return new Error('Document results payload is too large', self::ERROR_DOCUMENT_RESULTS_LIMIT);
		}

		return null;
	}

	/**
	 * @return array<int, array{state: string, memberId: ?int, error: ?string}>|null
	 */
	private function lockHandOutItemDocumentResults(Connection $connection, int $itemId): ?array
	{
		$sqlHelper = $connection->getSqlHelper();
		$idColumn = $sqlHelper->quote('ID');
		$documentResultsColumn = $sqlHelper->quote('DOCUMENT_RESULTS');

		$row = $connection->query(
			'SELECT ' . $documentResultsColumn
			. ' FROM ' . $sqlHelper->quote(Internal\HandOut\HandOutItemTable::getTableName())
			. ' WHERE ' . $idColumn . ' = ' . $itemId
			. ' FOR UPDATE',
		)->fetch();
		if (!$row)
		{
			return null;
		}

		$stored = $row['DOCUMENT_RESULTS'] ?? null;
		if ($stored === null || $stored === '')
		{
			return [];
		}

		$field = Internal\HandOut\HandOutItemTable::getEntity()->getField('DOCUMENT_RESULTS');
		if (!$field instanceof ArrayField)
		{
			return [];
		}

		try
		{
			$decoded = $field->decode($field->convertValueFromDb($stored));
		}
		catch (\Throwable)
		{
			return [];
		}

		return $this->normalizeDocumentResults($decoded);
	}

	private function rollbackDocumentResultTransaction(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
			// MySQL rolls back the savepoint before reporting that nested rollbacks are unsupported.
		}
	}

	/**
	 * @return array<int, array{state: string, memberId: ?int, error: ?string}>
	 */
	private function normalizeDocumentResults(mixed $stored): array
	{
		if (!is_array($stored))
		{
			return [];
		}

		$documentResults = [];
		foreach ($stored as $sourceDocumentId => $documentResult)
		{
			if (count($documentResults) >= self::MAX_DOCUMENT_RESULTS)
			{
				break;
			}
			if ($this->validateDocumentResults([$sourceDocumentId => $documentResult]) !== null)
			{
				continue;
			}

			$documentResults[$sourceDocumentId] = [
				'state' => $documentResult['state'],
				'memberId' => $documentResult['memberId'] ?? null,
				'error' => $documentResult['error'] ?? null,
			];
		}

		return $documentResults;
	}

	/**
	 * A stored value the code does not know reads as closed and never as still running: one such string -
	 * a row of a rolled back branch, a hand edit - must not throw a whole page of operations away, and it
	 * must not put the row back into the queue either.
	 */
	private function extractHandOutFromRow(array $row): HandOut
	{
		return new HandOut(
			createdById: (int)$row['CREATED_BY'],
			templateIds: array_map('intval', $row['TEMPLATE_IDS'] ?? []),
			deliveryMethods: $this->unpackDeliveryMethods((string)$row['DELIVERY_METHODS']),
			recipientCount: (int)$row['RECIPIENT_COUNT'],
			documentCount: (int)$row['DOCUMENT_COUNT'],
			queuedAt: DateTime::createFromMainDateTime($row['QUEUED_AT']),
			expiresAt: DateTime::createFromMainDateTime($row['EXPIRES_AT']),
			status: HandOutStatus::tryFrom((string)$row['STATUS']) ?? HandOutStatus::Failed,
			closedAt: DateTime::createFromMainDateTimeOrNull($row['CLOSED_AT'] ?? null),
			summaryDelivered: $row['SUMMARY_DELIVERED'] === Internal\HandOut\HandOutTable::SUMMARY_DELIVERED_YES,
			archiveStatus: ArchiveStatus::tryFrom((string)($row['ARCHIVE_STATUS'] ?? '')),
			archiveStartedAt: DateTime::createFromMainDateTimeOrNull($row['ARCHIVE_STARTED_AT'] ?? null),
			archiveFileId: isset($row['ARCHIVE_FILE_ID']) ? (int)$row['ARCHIVE_FILE_ID'] : null,
			archiveAttemptCount: max(0, (int)($row['ARCHIVE_ATTEMPT_COUNT'] ?? 0)),
			id: (int)$row['ID'],
			documentIds: array_map('intval', $row['DOCUMENT_IDS'] ?? []),
			wizardOperationId: isset($row['WIZARD_OPERATION_ID']) ? (int)$row['WIZARD_OPERATION_ID'] : null,
		);
	}

	private function updateArchiveByFilter(array $filter, array $fields): bool
	{
		$entity = Internal\HandOut\HandOutTable::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		[$update] = $sqlHelper->prepareUpdate(Internal\HandOut\HandOutTable::getTableName(), $fields);
		$where = Query::buildFilterSql($entity, $filter);
		if ($update === '' || $where === '')
		{
			return false;
		}

		$connection->queryExecute(
			'UPDATE ' . $sqlHelper->quote(Internal\HandOut\HandOutTable::getTableName())
			. " SET {$update} WHERE {$where}",
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	private function archiveTransitionResult(bool $updated): Result
	{
		$result = new Result();
		if (!$updated)
		{
			$result->addError(new Error('Hand-out archive state has changed'));
		}

		return $result;
	}

	/**
	 * @see extractHandOutFromRow() for the treatment of a status the code does not know
	 */
	private function extractHandOutItemFromRow(array $row): HandOutItem
	{
		return new HandOutItem(
			handOutId: (int)$row['HAND_OUT_ID'],
			userId: (int)$row['USER_ID'],
			status: HandOutItemStatus::tryFrom((string)$row['STATUS']) ?? HandOutItemStatus::Failed,
			failureReason: FailureReason::tryFrom((string)($row['FAILURE_REASON'] ?? '')),
			failureDetails: $row['FAILURE_DETAILS'] ?? null,
			dateIssued: DateTime::createFromMainDateTimeOrNull($row['DATE_ISSUED'] ?? null),
			delivered: $row['DELIVERED'] === Internal\HandOut\HandOutItemTable::DELIVERED_YES,
			id: (int)$row['ID'],
			documentResults: $this->normalizeDocumentResults($row['DOCUMENT_RESULTS'] ?? null),
		);
	}
}
