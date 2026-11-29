<?php

namespace Bitrix\Sign\Controllers\V1\B2e;

use Bitrix\Main;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Access\Service\SelectorSourceAccessService;
use Bitrix\Sign\Attribute;
use Bitrix\Sign\Engine\Controller;
use Bitrix\Sign\Item\Document\TemplateCollection;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Item\HandOut\IssuedRecord;
use Bitrix\Sign\Item\Hr\EntitySelector\Entity;
use Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection;
use Bitrix\Sign\Operation;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Result\HandOut\IssuedFileDownloadResult;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;
use Bitrix\Sign\Type\Hr\EntitySelector\EntityType;

/**
 * Handing documents out to a group of employees: the run of an operation, the volume it would have, and
 * the reading back of what came out of it.
 *
 * The client sends the entities of the selector and not a list of people, so both actions of the run
 * expand them on the server and check the right to read every source of the expansion first: the
 * composition of a foreign group must not become readable through the counter. The templates are
 * checked the same way, by the right to read each of them.
 *
 * The readings are the point of contact of the neighbouring subfeatures (API-03) and are gated apart
 * from the run, by ownership and not by a permission: the composition of an operation is read by the
 * person who started it, and the documents of an employee by that employee themselves.
 *
 * The tariff gates of B2E signing are not on this path by construction (AC-034): the recipients are
 * expanded by the counter of the selector and never go through the composition of a document.
 */
final class HandOut extends Controller
{
	public const ERROR_NOT_FOUND = 'SIGN_HAND_OUT_NOT_FOUND';
	public const ERROR_CURSOR_INVALID = 'SIGN_HAND_OUT_CURSOR_INVALID';
	public const ERROR_PAGE_INVALID = 'SIGN_HAND_OUT_PAGE_INVALID';
	public const ERROR_RECIPIENTS_EMPTY = 'SIGN_HAND_OUT_RECIPIENTS_EMPTY';
	public const ERROR_RECIPIENTS_INVALID = 'SIGN_HAND_OUT_RECIPIENTS_INVALID';
	public const ERROR_RECIPIENTS_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_RECIPIENTS_LIMIT_EXCEEDED';
	public const ERROR_RECIPIENT_SOURCES_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_RECIPIENT_SOURCES_LIMIT_EXCEEDED';
	public const ERROR_TEMPLATES_EMPTY = 'SIGN_HAND_OUT_TEMPLATES_EMPTY';
	public const ERROR_TEMPLATES_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_TEMPLATES_LIMIT_EXCEEDED';
	public const ERROR_DELIVERY_EMPTY = 'SIGN_HAND_OUT_DELIVERY_EMPTY';
	public const ERROR_DELIVERY_UNAVAILABLE = 'SIGN_HAND_OUT_DELIVERY_UNAVAILABLE';
	public const ERROR_TEMPLATE_ACCESS_DENIED = 'SIGN_HAND_OUT_TEMPLATE_ACCESS_DENIED';
	public const ERROR_TEMPLATE_INACTIVE = 'SIGN_HAND_OUT_TEMPLATE_INACTIVE';
	public const ERROR_AUTHOR_NAME_MISSING = 'SIGN_HAND_OUT_AUTHOR_NAME_MISSING';

	public const WARNING_RECIPIENTS_EMPTY = 'SIGN_HAND_OUT_WARNING_RECIPIENTS_EMPTY';
	public const WARNING_TEMPLATES_EMPTY = 'SIGN_HAND_OUT_WARNING_TEMPLATES_EMPTY';
	public const WARNING_TEMPLATE_INACTIVE = 'SIGN_HAND_OUT_WARNING_TEMPLATE_INACTIVE';
	public const WARNING_LARGE_VOLUME = 'SIGN_HAND_OUT_WARNING_LARGE_VOLUME';
	public const WARNING_AUTHOR_NAME_MISSING = 'SIGN_HAND_OUT_WARNING_AUTHOR_NAME_MISSING';

	/** Every code of an answer of this controller starts with it, and the phrase of a warning follows it. */
	private const CODE_PREFIX = 'SIGN_HAND_OUT_';

	/**
	 * Server-side cap on the number of templates one request may name. Not a product limit of the
	 * signing (AC-034): it bounds the request itself, the way the batch of the annulment does.
	 */
	private const MAX_TEMPLATE_COUNT = 100;

	/**
	 * Server-side cap on the entities of the selector one request may name, the counterpart of the cap
	 * on the templates. A hand-out to a whole department is one entity, so a hundred of them is already
	 * far past the way the form is filled in - and the right to read every one of them is checked before
	 * anybody is expanded.
	 */
	private const MAX_RECIPIENT_SOURCE_COUNT = 100;

	/**
	 * Server-side cap on the composition one operation may have. Not a product limit of the signing
	 * (AC-034): the whole composition is written by one statement inside one transaction and then walked
	 * once per template, so the request is bounded the way the batch move of the safe is. The typical
	 * hand-out is dozens of people, and a portal larger than this ceiling splits it in several.
	 */
	private const MAX_RECIPIENT_COUNT = 1000;

	/** How many rows the result grid asks for when the client names no size of its own. */
	private const DEFAULT_RESULT_PAGE_SIZE = 20;
	private const DEFAULT_ITEM_LIMIT = 50;
	private const MAX_ITEM_LIMIT = 200;

	/**
	 * A page of the personal list is counted in operations and not in documents: the documents one
	 * hand-out gave an employee are never split between two pages, so a page of it holds as many records
	 * as the kits of these operations hold documents.
	 */
	private const DEFAULT_RECORD_LIMIT = 20;
	private const MAX_RECORD_LIMIT = 50;

	/** The dates of the answers are machine-readable, the way the REST surfaces of the module write them. */
	private const DATE_FORMAT = \DateTimeInterface::ATOM;

	public function __construct(
		?Main\Request $request = null,
		private readonly ?SourceRepository $sourceRepository = null,
	)
	{
		parent::__construct($request);
	}

	public function configureActions(): array
	{
		$configuration = parent::configureActions();
		$configuration['downloadArchive']['-prefilters'] = [
			Main\Engine\ActionFilter\ContentType::class,
			Main\Engine\ActionFilter\HttpMethod::class,
		];
		$configuration['downloadArchive']['+prefilters'] = [
			new Main\Engine\ActionFilter\HttpMethod([
				Main\Engine\ActionFilter\HttpMethod::METHOD_POST,
			]),
			new Main\Engine\ActionFilter\CloseSession(),
		];

		return $configuration;
	}

	/**
	 * Starts the hand-out: the recipients are expanded, the operation and its positions are written, and
	 * the copies are built by the queue afterwards (AC-037).
	 *
	 * @param array<array{entityType: string, entityId: int|string}> $recipients
	 * @param int[] $templateIds
	 * @param string[] $deliveryMethods
	 */
	#[Attribute\ActionAccess(ActionDictionary::ACTION_B2E_HAND_OUT_RUN)]
	public function runAction(
		SelectorSourceAccessService $selectorSourceAccessService,
		array $recipients = [],
		array $templateIds = [],
		array $deliveryMethods = [],
	): array
	{
		// the fields of the form are checked in the order they are filled in, so the answer names the
		// field that is empty and not the first thing that fails (ERR-013, ERR-014)
		if ($recipients === [])
		{
			$this->addLocalizedError(self::ERROR_RECIPIENTS_EMPTY, 'ERROR_RECIPIENTS_EMPTY');

			return [];
		}

		if ($templateIds === [])
		{
			$this->addLocalizedError(self::ERROR_TEMPLATES_EMPTY, 'ERROR_TEMPLATES_EMPTY');

			return [];
		}

		$methods = $this->parseDeliveryMethods($deliveryMethods);
		if ($methods === [])
		{
			$this->addLocalizedError(self::ERROR_DELIVERY_EMPTY, 'ERROR_DELIVERY_EMPTY');

			return [];
		}

		$templatesResult = $this->loadTemplates($templateIds);
		if (!$templatesResult->isSuccess())
		{
			$this->addErrorsFromResult($templatesResult);

			return [];
		}

		/** @var TemplateCollection $templates */
		$templates = $templatesResult->getData()['templates'];
		if ($templatesResult->getData()['inactiveCount'] > 0)
		{
			$this->addLocalizedError(self::ERROR_TEMPLATE_INACTIVE, 'ERROR_TEMPLATE_INACTIVE');

			return [];
		}

		$createdById = $this->getCurrentUserId();
		if ($this->getAuthorName($createdById) === '')
		{
			$this->addLocalizedError(self::ERROR_AUTHOR_NAME_MISSING, 'ERROR_AUTHOR_NAME_MISSING');

			return [];
		}

		$recipientIds = $this->expandRecipients($recipients, $selectorSourceAccessService);
		if ($recipientIds === null)
		{
			return [];
		}

		if ($recipientIds === [])
		{
			// the field was filled in, so the refusal names what the expansion found and not the field
			$this->addLocalizedError(self::ERROR_RECIPIENTS_EMPTY, 'ERROR_RECIPIENTS_NOT_FOUND');

			return [];
		}

		$runResult = (new Operation\HandOut\Run(
			createdById: $createdById,
			templateIds: array_values($templates->getIdsWithoutNull()),
			recipientIds: $recipientIds,
			deliveryMethods: $methods,
		))->launch();
		if (!$runResult->isSuccess())
		{
			$this->addErrorsFromResult($runResult);

			return [];
		}

		return $runResult->getData();
	}

	/**
	 * The volume the hand-out would have and what the person starting it should know beforehand
	 * (AC-075). Nothing is written, so an empty composition is a warning here and not a refusal.
	 *
	 * @param array<array{entityType: string, entityId: int|string}> $recipients
	 * @param int[] $templateIds
	 */
	#[Attribute\ActionAccess(ActionDictionary::ACTION_B2E_HAND_OUT_RUN)]
	public function previewVolumeAction(
		SelectorSourceAccessService $selectorSourceAccessService,
		array $recipients = [],
		array $templateIds = [],
		array $deliveryMethods = [],
	): array
	{
		$templatesResult = $this->loadTemplates($templateIds);
		if (!$templatesResult->isSuccess())
		{
			$this->addErrorsFromResult($templatesResult);

			return [];
		}

		/** @var TemplateCollection $templates */
		$templates = $templatesResult->getData()['templates'];
		$inactiveCount = $templatesResult->getData()['inactiveCount'];

		$recipientIds = $this->expandRecipients($recipients, $selectorSourceAccessService);
		if ($recipientIds === null)
		{
			return [];
		}

		$recipientCount = count($recipientIds);
		$templateCount = $templates->count();
		$documentCount = $recipientCount * $templateCount;
		$archiveSelected = in_array(DeliveryMethod::Archive, $this->parseDeliveryMethods($deliveryMethods), true);

		return [
			'recipientCount' => $recipientCount,
			'documentCount' => $documentCount,
			'warnings' => $this->collectWarnings(
				$recipientCount,
				$templateCount,
				$inactiveCount,
				$documentCount,
				$archiveSelected,
			),
		];
	}

	/**
	 * The composition of one operation: what it was started with, how far it has got and what came out
	 * of it for every recipient (API-03).
	 *
	 * Read by the person who started the operation and by nobody else. The right to hand documents out is
	 * not asked for here: an operation already started stays readable to its author even after the right
	 * to start a new one has been taken away.
	 *
	 * An operation that is still running answers with the positions it has, and a position the queue has
	 * not reached yet stands in it as a waiting one: a composition without results is the normal state of
	 * a hand-out just started, not an error of the reading.
	 */
	// No #[Attribute\ActionAccess] on purpose: the gate of this reading is the ownership of the operation,
	// checked below against the author of it. A permission of the module would be the wrong gate here - it
	// is taken away and given back independently of the operations already started.
	public function getAction(
		int $operationId,
		int $page = 1,
		int $pageSize = self::DEFAULT_RESULT_PAGE_SIZE,
		?string $cursor = null,
		int $limit = 0,
	): array
	{
		if ($cursor !== null || $limit !== 0)
		{
			return $this->getCompositionByCursor($operationId, $cursor ?? '', $limit);
		}

		if ($page < 1 || $pageSize < 1)
		{
			$this->addLocalizedError(self::ERROR_PAGE_INVALID, 'ERROR_PAGE_INVALID');

			return [];
		}

		$result = $this->container->getHandOutResultService()->getForOwner(
			$operationId,
			$this->getCurrentUserId(),
			$page,
			min($pageSize, Service\HandOut\CompositionService::MAX_PAGE_SIZE),
		);
		if (!$result->isSuccess())
		{
			$this->addLocalizedError(self::ERROR_NOT_FOUND, 'ERROR_NOT_FOUND');

			return [];
		}

		$data = $result->getData();
		$handOut = $this->container->getHandOutRepository()->getById($operationId);
		if ($handOut !== null && $handOut->documentIds !== [])
		{
			$data['operation']['context'] = $this->presentOperationContext($handOut);
			$sourceContexts = $this->getSourceContexts($handOut);
			$itemIds = array_column($data['items'], 'itemId');
			$itemsById = [];
			foreach ($this->container->getHandOutRepository()->listItemsByIds($operationId, $itemIds) as $item)
			{
				$itemsById[$item->getId()] = $item;
			}
			foreach ($data['items'] as &$row)
			{
				$item = $itemsById[$row['itemId']] ?? null;
				if ($item !== null)
				{
					$row['documentResults'] = $this->presentDocumentResults($item, $sourceContexts);
					$row['delivered'] = $item->delivered;
				}
			}
			unset($row);
		}

		return $data;
	}

	private function getCompositionByCursor(int $operationId, string $cursor, int $limit): array
	{
		$afterId = $this->parseCursor($cursor);
		if ($afterId === null)
		{
			$this->addLocalizedError(self::ERROR_CURSOR_INVALID, 'ERROR_CURSOR_INVALID');

			return [];
		}

		$currentUserId = $this->getCurrentUserId();
		$repository = $this->container->getHandOutRepository();
		$handOut = $repository->getById($operationId);
		if ($handOut === null || $handOut->createdById !== $currentUserId)
		{
			$this->addLocalizedError(self::ERROR_NOT_FOUND, 'ERROR_NOT_FOUND');

			return [];
		}

		$limit = $this->resolveLimit($limit, self::DEFAULT_ITEM_LIMIT, self::MAX_ITEM_LIMIT);
		$items = $repository->listItemsPage($operationId, $limit + 1, $afterId)->toArray();
		$hasMore = count($items) > $limit;
		$items = array_slice($items, 0, $limit);
		$counts = $repository->countItemsByStatus($operationId);
		$sourceContexts = $this->getSourceContexts($handOut);
		$operation = [
			'id' => $handOut->getId(),
			'status' => $handOut->status->value,
			'recipientCount' => $handOut->recipientCount,
			'documentCount' => $handOut->documentCount,
			'issuedCount' => $counts[HandOutItemStatus::Issued->value] ?? 0,
			'failedCount' => ($counts[HandOutItemStatus::Skipped->value] ?? 0)
				+ ($counts[HandOutItemStatus::Failed->value] ?? 0),
			'dateIssued' => $repository->getLastIssuedAt($operationId)?->format(self::DATE_FORMAT),
		];
		if ($handOut->documentIds !== [])
		{
			$operation['context'] = $this->presentOperationContext($handOut);
		}

		$lastItem = $items === [] ? null : $items[array_key_last($items)];

		return [
			'operation' => $operation,
			'items' => array_map(
				fn(HandOutItem $item): array => $this->presentItem($item, $currentUserId, $sourceContexts),
				$items,
			),
			'nextCursor' => $hasMore ? $this->makeCursor($lastItem?->getId()) : null,
		];
	}

	/** @return array{wizardOperationId: ?int, sourceDocumentIds: list<int>} */
	private function presentOperationContext(\Bitrix\Sign\Item\HandOut\HandOut $handOut): array
	{
		return [
			'wizardOperationId' => $handOut->wizardOperationId,
			'sourceDocumentIds' => array_values($handOut->documentIds),
		];
	}

	/**
	 * Downloads snapshots of the selected result rows in one archive.
	 *
	 * @param list<mixed> $itemIds
	 */
	public function downloadArchiveAction(
		int $operationId,
		array $itemIds = [],
	): Main\Engine\Response\File|array
	{
		$result = (new Operation\HandOut\CreateSelectedArchive(
			operationId: $operationId,
			itemIds: $itemIds,
			userId: $this->getCurrentUserId(),
		))->launch();
		if (!$result instanceof IssuedFileDownloadResult)
		{
			$this->addErrorsFromResult($result);

			return [];
		}

		return (new Main\Engine\Response\File(
			(string)$result->archivePath,
			$result->fileName,
			'application/zip',
		))->showInline(false);
	}

	/**
	 * The documents handed out to an employee, the newest first (API-03).
	 *
	 * An employee reads their own list and nobody else's (DEV-Q07). The records of another person used to
	 * be opened by the right to hand documents out, but that right is not owner-scoped: anybody who may
	 * create a document could name any identifier and read back the titles and the dates of everything
	 * handed to that employee, including by other people. Nothing asks for the records of somebody else -
	 * the initiator sees their own operation through its composition - and opening a reading later is
	 * cheaper than narrowing one that has shipped.
	 */
	// No #[Attribute\ActionAccess] on purpose: the list belongs to the employee themselves, and a
	// permission of the initiator would close it for every employee who never had that permission.
	public function listByUserAction(int $userId = 0, string $cursor = '', int $limit = 0): array
	{
		$currentUserId = $this->getCurrentUserId();
		if ($userId > 0 && $userId !== $currentUserId)
		{
			$this->addAccessDeniedError();

			return [];
		}

		$beforeId = $this->parseCursor($cursor);
		if ($beforeId === null)
		{
			$this->addLocalizedError(self::ERROR_CURSOR_INVALID, 'ERROR_CURSOR_INVALID');

			return [];
		}

		$page = $this->container->getHandOutIssuedRecordService()->listByUser(
			$currentUserId,
			$this->resolveLimit($limit, self::DEFAULT_RECORD_LIMIT, self::MAX_RECORD_LIMIT),
			$beforeId,
		);

		return [
			'items' => array_map(
				fn(IssuedRecord $record): array => $this->presentRecord($record, $currentUserId),
				$page->records,
			),
			'nextCursor' => $this->makeCursor($page->nextCursorId),
		];
	}

	/**
	 * The state of a position is not the same thing as the delivery of it: the documents are built by the
	 * queue and only then sent, so an issued position stays undelivered until the card reaches the
	 * employee. The timeline of the process shows the two apart, hence both are answered.
	 *
	 * `fileUrl` carries the kit of the reader themselves and of nobody else, so in this reading it is
	 * filled on one position at most - the one of the initiator, when they handed the documents out to a
	 * group they belong to - and is null on every other. That is not a gap of this answer: a link is
	 * issued to the employee it was written for (see makeKitUrl()), and the way of the initiator to the
	 * files of the others is the archive of the whole operation, a subject of its own.
	 *
	 * @return array{
	 *     userId: int, status: string, delivered: bool, failureReason: ?string, dateIssued: ?string,
	 *     fileUrl: ?string,
	 * }
	 */
	private function presentItem(HandOutItem $item, int $currentUserId, array $sourceContexts = []): array
	{
		$result = [
			'userId' => $item->userId,
			'status' => $item->status->value,
			'delivered' => $item->delivered,
			'failureReason' => $item->failureReason?->value,
			'dateIssued' => $item->dateIssued?->format(self::DATE_FORMAT),
			'fileUrl' => $this->makeKitUrl($item, $currentUserId),
		];
		if ($sourceContexts !== [] || $item->documentResults !== [])
		{
			$result['documentResults'] = $this->presentDocumentResults($item, $sourceContexts);
		}

		return $result;
	}

	/**
	 * @param array<int, array<string, int|string|null>> $sourceContexts
	 * @return list<array{sourceDocumentId: int, state: string, error: ?string, errorMessage: ?string, context: array}>
	 */
	private function presentDocumentResults(HandOutItem $item, array $sourceContexts): array
	{
		Loc::loadMessages(Main\Loader::getLocal('modules/sign/lib/Service/HandOut/ChatMessageService.php'));
		$sourceDocumentIds = array_values(array_unique([
			...array_keys($sourceContexts),
			...array_keys($item->documentResults),
		]));
		$results = [];
		foreach ($sourceDocumentIds as $sourceDocumentId)
		{
			$documentResult = $item->documentResults[$sourceDocumentId] ?? null;
			$state = is_array($documentResult) ? (string)($documentResult['state'] ?? 'pending') : 'pending';
			$error = $state === HandOutItem::DOCUMENT_RESULT_STATE_ERROR ? 'SIGN_HAND_OUT_BUILD_FAILED' : null;
			$results[] = [
				'sourceDocumentId' => $sourceDocumentId,
				'state' => $state,
				'error' => $error,
				'errorMessage' => $error === null ? null : Loc::getMessage(
					'SIGN_HAND_OUT_CHAT_RECIPIENT_PARTIAL_PLURAL_0',
					['#FAILED_COUNT#' => '1'],
				),
				'context' => $sourceContexts[$sourceDocumentId] ?? [],
			];
		}

		return $results;
	}

	/** @return array<int, array<string, int|string|null>> */
	private function getSourceContexts(\Bitrix\Sign\Item\HandOut\HandOut $handOut): array
	{
		if ($handOut->documentIds === [] || $handOut->getId() < 1)
		{
			return [];
		}

		$contexts = [];
		$repository = $this->sourceRepository ?? new SourceRepository();
		foreach ($repository->listByHandOutId($handOut->getId()) as $source)
		{
			if (!$source->isDocumentSnapshot())
			{
				continue;
			}

			$context = is_array($source->snapshot['context'] ?? null) ? $source->snapshot['context'] : [];
			$contexts[$source->sourceDocumentId] = array_intersect_key($context, array_flip([
				'entityType',
				'entityTypeId',
				'entityId',
			]));
		}

		return $contexts;
	}

	/**
	 * The records of the reader themselves, so every one of them that still holds a snapshot carries the
	 * link to it.
	 *
	 * @return array{operationId: int, documentId: int, documentName: string, dateIssued: ?string, fileUrl: ?string}
	 */
	private function presentRecord(IssuedRecord $record, int $currentUserId): array
	{
		$result = [
			'operationId' => $record->operationId,
			'documentId' => $record->documentId,
			'documentName' => $record->documentName,
			'dateIssued' => $record->dateIssued?->format(self::DATE_FORMAT),
			'fileUrl' => $record->snapshotMemberId === null
				? null
				: $this->makeIssuedFileUrl(IssuedFileSubject::ItemDocument, $record->snapshotMemberId, $currentUserId)
			,
		];
		if ($record->sourceDocumentId !== null)
		{
			$result['sourceDocumentId'] = $record->sourceDocumentId;
			$result['context'] = $record->context;
		}

		return $result;
	}

	/**
	 * The archive of the kit of one recipient, and only for the recipient themselves.
	 *
	 * The signature of a handed-out file carries the employee it was issued for, and the download asks
	 * the subject whether the current user belongs to it (API-05), so a link handed to anybody else opens
	 * with a refusal. The initiator reading the composition of their own operation is not a recipient of
	 * it: their way to the files is the archive of the whole operation, a subject of its own that belongs
	 * to the neighbouring subfeature. A position that has not been issued has nothing to pack.
	 */
	private function makeKitUrl(HandOutItem $item, int $currentUserId): ?string
	{
		if (
			$item->id === null
			|| $item->userId !== $currentUserId
			|| (
				$item->status !== HandOutItemStatus::Issued
				&& !($item->status === HandOutItemStatus::Failed && $item->hasSuccessfulDocumentResult())
			)
		)
		{
			return null;
		}

		return $this->makeIssuedFileUrl(IssuedFileSubject::Item, $item->getId(), $currentUserId);
	}

	private function makeIssuedFileUrl(IssuedFileSubject $subject, int $subjectId, int $userId): ?string
	{
		$result = (new Operation\HandOut\GetIssuedFileUrl($subject, $subjectId, $userId))->launch();
		if (!$result->isSuccess())
		{
			return null;
		}

		$url = (string)($result->getData()['url'] ?? '');

		return $url === '' ? null : $url;
	}

	/**
	 * The cursor of a page is the position the next one continues from, and it carries no rights of its
	 * own: both readings are narrowed by the server - the composition to the operation of the person
	 * asking, the personal list to the person asking themselves - so a cursor taken from another page
	 * opens no row that the request itself does not already open.
	 *
	 * @return int|null null when the value is not a cursor at all
	 */
	private function parseCursor(string $cursor): ?int
	{
		if ($cursor === '')
		{
			return 0;
		}

		return preg_match('/^[1-9][0-9]{0,18}$/', $cursor) === 1 ? (int)$cursor : null;
	}

	private function makeCursor(?int $cursorId): ?string
	{
		return $cursorId === null ? null : (string)$cursorId;
	}

	private function resolveLimit(int $limit, int $default, int $max): int
	{
		return $limit < 1 ? $default : min($limit, $max);
	}

	/**
	 * @return list<array{code: string, message: string}>
	 */
	private function collectWarnings(
		int $recipientCount,
		int $templateCount,
		int $inactiveCount,
		int $documentCount,
		bool $archiveSelected,
	): array
	{
		$warnings = [];
		if ($recipientCount === 0)
		{
			$warnings[] = $this->makeWarning(self::WARNING_RECIPIENTS_EMPTY);
		}

		if ($templateCount === 0)
		{
			$warnings[] = $this->makeWarning(self::WARNING_TEMPLATES_EMPTY);
		}

		if ($inactiveCount > 0)
		{
			$warnings[] = $this->makeWarning(self::WARNING_TEMPLATE_INACTIVE, ['#COUNT#' => $inactiveCount]);
		}

		if ($archiveSelected && $this->isLargeVolume($documentCount))
		{
			$warnings[] = $this->makeWarning(self::WARNING_LARGE_VOLUME, ['#COUNT#' => $documentCount]);
		}

		if ($this->getAuthorName($this->getCurrentUserId()) === '')
		{
			$warnings[] = $this->makeWarning(self::WARNING_AUTHOR_NAME_MISSING);
		}

		return $warnings;
	}

	/**
	 * A hand-out is large when its copies no longer fit into the shortest waiting term the queue has:
	 * from that point on the operation lives longer than the screen it was started from, and that is
	 * exactly what the person starting it is warned about.
	 */
	private function isLargeVolume(int $documentCount): bool
	{
		$queueService = $this->container->getHandOutQueueService();

		return $queueService->getWaitingTermSeconds($documentCount) > $queueService->getWaitingTermSeconds(1);
	}

	/**
	 * @return array{code: string, message: string}
	 */
	private function makeWarning(string $code, array $replace = []): array
	{
		// A warning has one text, so its code names its phrase - unlike a refusal, which may be
		// explained differently depending on what led to it.
		return [
			'code' => $code,
			'message' => $this->getPhrase(substr($code, strlen(self::CODE_PREFIX)), $replace),
		];
	}

	/**
	 * Expansion of the entities of the selector into the recipients themselves.
	 *
	 * @param array<array{entityType: string, entityId: int|string}> $recipients
	 *
	 * @return list<int>|null null when the request has been answered with an error already
	 */
	private function expandRecipients(array $recipients, SelectorSourceAccessService $accessService): ?array
	{
		if (count($recipients) > self::MAX_RECIPIENT_SOURCE_COUNT)
		{
			$this->addLocalizedError(
				self::ERROR_RECIPIENT_SOURCES_LIMIT_EXCEEDED,
				'ERROR_RECIPIENT_SOURCES_LIMIT_EXCEEDED',
				['#LIMIT#' => self::MAX_RECIPIENT_SOURCE_COUNT],
			);

			return null;
		}

		$entities = $this->makeEntityCollection($recipients);
		if ($entities === null)
		{
			$this->addLocalizedError(self::ERROR_RECIPIENTS_INVALID, 'ERROR_RECIPIENTS_INVALID');

			return null;
		}

		if ($entities->count() === 0)
		{
			return [];
		}

		// The sources of the expansion come from the request, so the right to read each of them is
		// checked before their composition is read.
		if (!$accessService->checkEntityCollection($entities)->isSuccess())
		{
			$this->addAccessDeniedError();

			return null;
		}

		// A refusal of electronic signing is no reason to leave an employee without their paper copies:
		// they are the very audience of the hand-out.
		$result = $this->container->getMemberService()->resolveUniqueSignerIds($entities, excludeRejected: false);
		if (!$result->isSuccess())
		{
			// an expansion that found nobody is an empty composition and not a failure of the request:
			// the run answers it as an empty field, the preview as a warning (ERR-008)
			if ($result->getErrorCollection()->getErrorByCode('SIGN_B2E_MEMBER_SELECTION_EMPTY') !== null)
			{
				return [];
			}

			$this->addErrorsFromResult($result);

			return null;
		}

		$recipientIds = array_values(array_map('intval', $result->getData()['userIds'] ?? []));
		if (count($recipientIds) > self::MAX_RECIPIENT_COUNT)
		{
			// the groups are readable and the composition is real: the refusal names the size it has and
			// the size one operation may hold, so the person knows how to split it
			$this->addLocalizedError(
				self::ERROR_RECIPIENTS_LIMIT_EXCEEDED,
				'ERROR_RECIPIENTS_LIMIT_EXCEEDED',
				['#COUNT#' => count($recipientIds), '#LIMIT#' => self::MAX_RECIPIENT_COUNT],
			);

			return null;
		}

		return $recipientIds;
	}

	/**
	 * @param array<array{entityType: string, entityId: int|string}> $recipients
	 *
	 * @return EntityCollection|null null when the payload is not a composition of selector entities
	 */
	private function makeEntityCollection(array $recipients): ?EntityCollection
	{
		$entities = new EntityCollection();
		foreach ($recipients as $recipient)
		{
			if (!is_array($recipient) || !isset($recipient['entityType'], $recipient['entityId']))
			{
				return null;
			}

			if (!is_scalar($recipient['entityType']) || !is_scalar($recipient['entityId']))
			{
				return null;
			}

			$entity = Entity::createFromStrings(
				entityId: (string)$recipient['entityId'],
				entityType: (string)$recipient['entityType'],
			);
			if ($entity->entityType === EntityType::Unknown || $entity->entityId < 1)
			{
				return null;
			}

			$entities->add($entity);
		}

		return $entities;
	}

	/**
	 * Templates of the request, checked by the right to read each of them and by their readiness.
	 *
	 * A template that does not exist and a template of another person are answered alike: otherwise the
	 * refusal itself would tell which identifiers are taken (ERR-007).
	 *
	 * @param int[] $templateIds
	 *
	 * @return Main\Result data: `templates` - the issuable ones, `inactiveCount` - how many are not
	 */
	private function loadTemplates(array $templateIds): Main\Result
	{
		$result = new Main\Result();
		$ids = [];
		foreach ($templateIds as $templateId)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0)
			{
				$ids[$templateId] = $templateId;
			}
		}
		$ids = array_values($ids);

		if ($ids === [])
		{
			return $result->setData(['templates' => new TemplateCollection(), 'inactiveCount' => 0]);
		}

		if (count($ids) > self::MAX_TEMPLATE_COUNT)
		{
			return $result->addError($this->makeLocalizedError(
				self::ERROR_TEMPLATES_LIMIT_EXCEEDED,
				'ERROR_TEMPLATES_LIMIT_EXCEEDED',
				['#LIMIT#' => self::MAX_TEMPLATE_COUNT],
			));
		}

		$templates = $this->container->getDocumentTemplateRepository()->getByIds($ids);
		if ($templates->count() !== count($ids))
		{
			return $result->addError(
				$this->makeLocalizedError(self::ERROR_TEMPLATE_ACCESS_DENIED, 'ERROR_TEMPLATE_ACCESS_DENIED'),
			);
		}

		$accessService = $this->container->getTemplateAccessService();
		$accessController = new AccessController($this->getCurrentUserId());
		foreach ($templates as $template)
		{
			if (!$accessService->hasAccessToRead($template, $accessController))
			{
				return $result->addError(
					$this->makeLocalizedError(self::ERROR_TEMPLATE_ACCESS_DENIED, 'ERROR_TEMPLATE_ACCESS_DENIED'),
				);
			}
		}

		$issuable = $this->container->getHandOutTemplateService()->filterIssuable($templates);

		return $result->setData([
			'templates' => $issuable,
			'inactiveCount' => $templates->count() - $issuable->count(),
		]);
	}

	/**
	 * The name the configuration of the service document is owned by: the service refuses a document
	 * whose owner has no name, so an operation started by such an author would only wait out its term.
	 */
	private function getAuthorName(int $userId): string
	{
		// the name is built out of three legal fields and each of them falls back to the row of the
		// author, so the row is read once instead of once per field
		(new Service\HandOut\ProfileCache($this->container->getServiceProfileProvider()))->warmUp($userId);

		return $this->container->getHandOutServiceDocumentService()->resolveInitiatorName($userId);
	}

	private function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	private function addLocalizedError(string $code, string $phrase, array $replace = []): void
	{
		$this->addError($this->makeLocalizedError($code, $phrase, $replace));
	}

	/**
	 * The code of the answer and the phrase of its message are given apart: one code may be answered
	 * with different messages - an empty field of recipients and a group holding nobody are the same
	 * refusal for the client and two different explanations for the person (ERR-008).
	 */
	private function makeLocalizedError(string $code, string $phrase, array $replace = []): Main\Error
	{
		return new Main\Error($this->getPhrase($phrase, $replace), $code);
	}

	private function getPhrase(string $phrase, array $replace = []): string
	{
		return (string)Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_HAND_OUT_' . $phrase, $replace);
	}

	/**
	 * @param string[] $deliveryMethods
	 *
	 * @return list<DeliveryMethod>
	 */
	private function parseDeliveryMethods(array $deliveryMethods): array
	{
		$methods = [];
		foreach ($deliveryMethods as $deliveryMethod)
		{
			if (!is_string($deliveryMethod))
			{
				continue;
			}

			$method = DeliveryMethod::tryFrom($deliveryMethod);
			if ($method !== null)
			{
				$methods[$method->value] = $method;
			}
		}

		return array_values($methods);
	}
}
