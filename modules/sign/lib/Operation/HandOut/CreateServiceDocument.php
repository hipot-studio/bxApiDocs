<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\Source;
use Bitrix\Sign\Operation\ConfigureFillAndStart;
use Bitrix\Sign\Repository\BlankRepository;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Service;
use Psr\Log\LoggerInterface;

/**
 * The service document of one pair of a hand-out operation and a template: registered without a CRM
 * element, uploaded off the blank of the template, given a member for every recipient of the operation
 * and configured on the signing service once.
 *
 * Every member is created before the configuration on purpose: the service creates its members by the
 * configuration alone, and a second configuration of the same document clears the first one together
 * with the values already filled into it. So the composition of the operation - which never grows after
 * the press of the button - is the composition of the document.
 *
 * The blank is not copied: the document points at the blank of the template document the way a copy of
 * a template does, and the upload reuses what the service already holds for it.
 *
 * A pair whose document is already registered and uploaded is continued and not started over: the one
 * rule of rollback lives here, so a document picked up by a later pass is kept or removed by the same
 * reasons a fresh one is.
 *
 * This is the expensive half of the first pass of an operation and it is charged to the queue as one
 * copy: on the contract maximum of a hundred templates and a thousand recipients the first pass registers
 * and uploads a document per template and writes a thousand members for each of them. The preparation
 * itself runs whole, without a place for the clock of the pass to stop it: the registration, the upload
 * and the composition of the document go in one piece. What follows it - the filling of the fields of
 * that document - is left again between two of its batches (IssueForRecipient::isPassOutOfTime()). The
 * way out of the rest is a step of the queue of its own for the preparation.
 */
final class CreateServiceDocument implements Contract\Operation
{
	/**
	 * Recipients one batch of members is written for. The composition of an operation reaches
	 * `Controllers\V1\B2e\HandOut::MAX_RECIPIENT_COUNT` people, and neither the memory of the pass nor
	 * one insert has to hold all of them at once.
	 */
	private const RECIPIENT_BATCH_SIZE = 300;

	/** What the service answers while the blank of the document is still being assembled. */
	private const DOCUMENT_NOT_READY_ERROR_CODE = 'DOCUMENT_INCORRECT_STATE';

	private readonly Service\Sign\DocumentService $documentService;
	private readonly Service\HandOut\ServiceDocumentService $serviceDocumentService;
	private readonly DocumentRepository $documentRepository;
	private readonly HandOutRepository $handOutRepository;
	private readonly BlankRepository $blankRepository;
	private readonly BlockRepository $blockRepository;
	private readonly FileRepository $fileRepository;
	private readonly SourceRepository $sourceRepository;
	private readonly LoggerInterface $logger;
	private ?int $ownedBlankId = null;
	/** @var list<int> */
	private array $ownedBlockIds = [];
	/** @var list<int> */
	private array $ownedFileIds = [];

	public function __construct(
		private readonly HandOut $handOut,
		private readonly ?Item\Document $templateDocument,
		?LoggerInterface $logger = null,
		private readonly ?Source $source = null,
		?BlankRepository $blankRepository = null,
		?BlockRepository $blockRepository = null,
		?SourceRepository $sourceRepository = null,
		?FileRepository $fileRepository = null,
	)
	{
		$container = Service\Container::instance();
		$this->documentService = $container->getDocumentService();
		$this->serviceDocumentService = $container->getHandOutServiceDocumentService();
		$this->documentRepository = $container->getDocumentRepository();
		$this->handOutRepository = $container->getHandOutRepository();
		$this->blankRepository = $blankRepository ?? $container->getBlankRepository();
		$this->blockRepository = $blockRepository ?? $container->getBlockRepository();
		$this->fileRepository = $fileRepository ?? $container->getFileRepository();
		$this->sourceRepository = $sourceRepository ?? new SourceRepository();
		$this->logger = $logger ?? $container->getLogger('HandOut');
	}

	/**
	 * @return Main\Result data: `document` - the configured service document
	 */
	public function launch(): Main\Result
	{
		$result = new Main\Result();
		if ($this->handOut->id === null)
		{
			return $result->addError(new Main\Error('Hand-out operation is not saved'));
		}

		if (!$this->isSourceValid() && !$this->isTemplateValid())
		{
			return $result->addError(new Main\Error('Hand-out document source is invalid'));
		}

		$document = $this->serviceDocumentService->findUploadedDocument(
			$this->handOut,
			$this->getSourceDocumentId(),
		);
		if ($document === null)
		{
			$prepareResult = $this->prepareDocument();
			if (!$prepareResult->isSuccess())
			{
				return $prepareResult;
			}
			$document = $prepareResult->getData()['document'] ?? null;
			if (!$document instanceof Item\Document)
			{
				return $prepareResult->isSuccess()
					? $result->addError(new Main\Error('Service document of the hand-out is not registered'))
					: $prepareResult;
			}
		}

		// Walked again by a pass that picked the document up: the batch leaves a recipient who already
		// has their member alone, and a pair whose members were written only in part is completed here
		// before the configuration - the service learns its members by the configuration and by nothing
		// after it.
		$membersResult = $this->createMembers($document);
		if (!$membersResult->isSuccess())
		{
			return $this->rollback($membersResult, (int)$document->id);
		}

		$configureResult = (new ConfigureDocument($document))->launch();
		if (!$configureResult->isSuccess())
		{
			// The service assembles the blank of a freshly uploaded document in a background of its own,
			// and the configuration of one that has not finished it is refused. Such a document is whole
			// and only early, so it is kept: the next pass of the queue configures this very document
			// instead of registering a second one beside it.
			if ($this->isDocumentNotAssembledYet($configureResult, $document))
			{
				return $configureResult;
			}

			return $this->rollback($configureResult, (int)$document->id);
		}

		if ($this->source !== null)
		{
			$linkResult = $this->sourceRepository->setServiceDocumentId($this->source, (int)$document->id);
			if (!$linkResult->isSuccess())
			{
				return $linkResult;
			}
		}

		return $result->setData(['document' => $document]);
	}

	/**
	 * Registration of the document of the pair and the upload of the blank of its template behind it.
	 * Everything the pair needs before it can be configured, and the only part a pass that picked an
	 * early document up skips.
	 *
	 * @return Main\Result data: `document` - the uploaded document, yet to be configured
	 */
	private function prepareDocument(): Main\Result
	{
		$result = new Main\Result();
		$initiator = $this->serviceDocumentService->resolveInitiatorName($this->handOut->createdById);
		if ($initiator === '')
		{
			return $result->addError(new Main\Error('Author of the hand-out has no name'));
		}

		$blankResult = $this->getBlankId();
		if (!$blankResult->isSuccess())
		{
			return $blankResult;
		}

		$registerResult = $this->documentService->register(
			blankId: (int)($blankResult->getData()['blankId'] ?? 0),
			createdById: $this->handOut->createdById,
			title: $this->getTitle(),
			creationSource: $this->serviceDocumentService->makeCreationSource($this->handOut),
		);
		if (!$registerResult->isSuccess())
		{
			$partialDocumentId = (int)($registerResult->getData()['documentId'] ?? 0);
			if ($partialDocumentId < 1)
			{
				$partialDocument = $registerResult->getData()['document'] ?? null;
				$partialDocumentId = $partialDocument instanceof Item\Document ? (int)$partialDocument->id : 0;
			}
			if ($partialDocumentId > 0)
			{
				return $this->rollback($registerResult, $partialDocumentId);
			}

			$this->deleteOwnedBlank($registerResult);

			return $registerResult;
		}

		$document = $registerResult->getData()['document'] ?? null;
		if (!$document instanceof Item\Document)
		{
			$documentId = (int)($registerResult->getData()['documentId'] ?? 0);
			$document = $documentId > 0 ? $this->documentRepository->getById($documentId) : null;
		}
		if (!$document instanceof Item\Document || $document->id === null || $document->uid === null)
		{
			return $result->addError(new Main\Error('Service document of the hand-out is not registered'));
		}

		// The owner of the configuration is written here and not taken from the registration: the queue
		// runs on an agent, where the name of the current user is the name of nobody.
		$document->initiator = $initiator;
		$document->createdFromDocumentId = $this->getSourceDocumentId();
		$this->applySourceDocumentContext($document);
		$updateResult = $this->documentRepository->update($document);
		if (!$updateResult->isSuccess())
		{
			return $this->rollback($updateResult, (int)$document->id);
		}

		$uploadResult = $this->documentService->upload($document->uid, $this->source !== null);
		if (!$uploadResult->isSuccess())
		{
			return $this->rollback($uploadResult, (int)$document->id);
		}

		$uploadedDocument = $uploadResult->getData()['document'] ?? null;
		if ($uploadedDocument instanceof Item\Document)
		{
			$document = $uploadedDocument;
		}

		return $result->setData(['document' => $document]);
	}

	private function isTemplateValid(): bool
	{
		return $this->source === null
			&& $this->templateDocument?->id !== null
			&& $this->templateDocument->blankId !== null;
	}

	private function isSourceValid(): bool
	{
		return $this->templateDocument === null
			&& $this->source !== null
			&& $this->source->isDocumentSnapshot()
			&& $this->source->handOutId === $this->handOut->getId()
			&& $this->source->sourceDocumentId > 0
			&& $this->source->snapshot !== [];
	}

	private function getSourceDocumentId(): int
	{
		return $this->source?->sourceDocumentId ?? (int)$this->templateDocument?->id;
	}

	private function getTitle(): string
	{
		return (string)($this->source?->snapshot['document']['title'] ?? $this->templateDocument?->title);
	}

	/** @return Main\Result data: `blankId` */
	private function getBlankId(): Main\Result
	{
		$result = new Main\Result();
		if ($this->source === null)
		{
			return $result->setData(['blankId' => (int)$this->templateDocument?->blankId]);
		}

		$files = new Item\Fs\FileCollection();
		foreach ($this->source->snapshot['files'] ?? [] as $fileData)
		{
			$fileId = (int)($fileData['fileId'] ?? 0);
			$file = $fileId > 0 ? $this->fileRepository->copyById($fileId) : null;
			if ($file?->id === null)
			{
				$this->deleteOwnedFiles($result);

				return $result->addError(new Main\Error('Current document snapshot file is unavailable'));
			}
			$this->ownedFileIds[] = $file->id;
			$files->addItem($file);
		}
		if ($files->empty())
		{
			$this->deleteOwnedFiles($result);

			return $result->addError(new Main\Error('Current document snapshot has no files'));
		}

		$blankData = $this->source->snapshot['blank'] ?? [];
		$blank = new Item\Blank(
			title: (string)($blankData['title'] ?? $this->getTitle()),
			fileCollection: $files,
			scenario: isset($blankData['scenario']) ? (string)$blankData['scenario'] : null,
			createdById: $this->handOut->createdById,
			hasPlaceholders: (bool)($blankData['hasPlaceholders'] ?? false),
		);
		$addResult = $this->blankRepository->add($blank);
		if (!$addResult->isSuccess() || $blank->id === null)
		{
			$result->addErrors($addResult->getErrors());
			$this->deleteOwnedFiles($result);

			return $result;
		}
		$this->ownedBlankId = $blank->id;
		$this->ownedFileIds = [];

		$blocks = new Item\BlockCollection();
		foreach ($this->source->snapshot['blocks'] ?? [] as $blockData)
		{
			$position = is_array($blockData['position'] ?? null)
				? new Item\Block\Position(...$blockData['position'])
				: null;
			$style = is_array($blockData['style'] ?? null)
				? new Item\Block\Style(...$blockData['style'])
				: null;
			$blocks->add(new Item\Block(
				party: (int)($blockData['party'] ?? 0),
				type: (string)($blockData['type'] ?? ''),
				code: (string)($blockData['code'] ?? ''),
				blankId: $blank->id,
				position: $position,
				data: is_array($blockData['data'] ?? null) ? $blockData['data'] : [],
				style: $style,
				role: isset($blockData['role']) ? (string)$blockData['role'] : null,
			));
		}
		$blocksResult = $this->blockRepository->addCollection($blocks);
		$this->ownedBlockIds = array_values(array_filter(array_map(
			static fn(Item\Block $block): int => (int)$block->id,
			$blocks->toArray(),
		)));
		if (!$blocksResult->isSuccess())
		{
			$this->deleteOwnedBlank($result);

			return $result->addErrors($blocksResult->getErrors());
		}

		return $result->setData(['blankId' => $blank->id]);
	}

	private function applySourceDocumentContext(Item\Document $document): void
	{
		if ($this->source === null || !$this->source->isDocumentSnapshot())
		{
			return;
		}

		$snapshot = $this->source->snapshot['document'] ?? [];
		$document->langId = isset($snapshot['langId']) ? (string)$snapshot['langId'] : null;
		$document->companyEntityId = isset($snapshot['companyEntityId']) ? (int)$snapshot['companyEntityId'] : null;
		$document->companyUid = isset($snapshot['companyUid']) ? (string)$snapshot['companyUid'] : null;
		$document->representativeId = isset($snapshot['representativeId']) ? (int)$snapshot['representativeId'] : null;
		$document->scheme = isset($snapshot['scheme']) ? (string)$snapshot['scheme'] : null;
		$document->regionDocumentType = isset($snapshot['regionDocumentType'])
			? (string)$snapshot['regionDocumentType']
			: null;
		$document->externalId = isset($snapshot['externalId']) ? (string)$snapshot['externalId'] : null;
		$document->externalDateCreate = isset($snapshot['externalDateCreate'])
			? Main\Type\DateTime::createFromTimestamp((int)$snapshot['externalDateCreate'])
			: null;
		$document->externalIdSourceType = isset($snapshot['externalIdSourceType'])
			? \Bitrix\Sign\Type\Document\ExternalIdSourceType::tryFrom((string)$snapshot['externalIdSourceType'])
			: null;
		$document->externalDateCreateSourceType = isset($snapshot['externalDateCreateSourceType'])
			? \Bitrix\Sign\Type\Document\ExternalDateCreateSourceType::tryFrom(
				(string)$snapshot['externalDateCreateSourceType'],
			)
			: null;
		$document->providerCode = isset($snapshot['providerCode']) ? (string)$snapshot['providerCode'] : null;
		$document->hcmLinkCompanyId = isset($snapshot['hcmLinkCompanyId']) ? (int)$snapshot['hcmLinkCompanyId'] : null;
		$document->hcmLinkDateSettingId = isset($snapshot['hcmLinkDateSettingId'])
			? (int)$snapshot['hcmLinkDateSettingId']
			: null;
		$document->hcmLinkExternalIdSettingId = isset($snapshot['hcmLinkExternalIdSettingId'])
			? (int)$snapshot['hcmLinkExternalIdSettingId']
			: null;
		$document->hcmLinkDocumentTypeSettingId = isset($snapshot['hcmLinkDocumentTypeSettingId'])
			? (int)$snapshot['hcmLinkDocumentTypeSettingId']
			: null;
	}

	/**
	 * The race with the background assembly of the blank on the service, told apart from a real
	 * divergence of the two sides by the state the service reports back (DTO-01).
	 */
	private function isDocumentNotAssembledYet(Main\Result $result, Item\Document $document): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() !== self::DOCUMENT_NOT_READY_ERROR_CODE)
			{
				continue;
			}

			$this->logStatusMismatch($error, $document);

			return true;
		}

		return false;
	}

	/**
	 * The one refusal covers two different things: a race with the background assembly, which is
	 * ordinary and stays silent, and a divergence of the portal and the service, which is not. Only the
	 * second is written down - the decision to keep the document for the next pass is the same either
	 * way, and without a record a divergence here reads as a slow service and closes the operation by
	 * its term with nothing in the log to point at.
	 *
	 * A service that reports no state is an older one, and silence is what the portal did before it
	 * learned to ask; otherwise every race against such a service would produce a false record. The
	 * list of divergent states is shared with the main path of the sending
	 * (`ConfigureFillAndStart::logStatusMismatch()`).
	 */
	private function logStatusMismatch(Main\Error $error, Item\Document $document): void
	{
		$customData = $error->getCustomData();
		$serviceState = $customData['has'] ?? null;
		if (!in_array($serviceState, ConfigureFillAndStart::SERVICE_DIVERGENT_STATUSES, true))
		{
			return;
		}

		$this->logger->error(
			'Hand-out document {uid} state diverged: portal {portalStatus}, signing service {serviceStatus}',
			[
				'uid' => $document->uid,
				'portalStatus' => $document->status,
				'serviceStatus' => $serviceState,
				'expectedByService' => $customData['expected'] ?? [],
				'handOutId' => $this->handOut->getId(),
				'templateDocumentId' => $this->getSourceDocumentId(),
			],
		);
	}

	/**
	 * The composition of the operation is read page by page and written as a batch of members per page:
	 * the whole composition of a hand-out to a department is a thousand rows, and it is read again for
	 * every template of the operation.
	 */
	private function createMembers(Item\Document $document): Main\Result
	{
		$result = new Main\Result();
		$handOutId = $this->handOut->getId();
		$cursor = 0;
		$recipientCount = 0;

		while (true)
		{
			$items = $this->handOutRepository->listItemsPage($handOutId, self::RECIPIENT_BATCH_SIZE, $cursor);
			if ($items->isEmpty())
			{
				break;
			}

			$userIds = [];
			foreach ($items as $item)
			{
				$userIds[] = $item->userId;
				$cursor = max($cursor, $item->getId());
			}

			$membersResult = $this->serviceDocumentService->addRecipientMembers($document, $userIds);
			if (!$membersResult->isSuccess())
			{
				return $membersResult;
			}

			$recipientCount += count($items);
		}

		return $recipientCount === 0
			? $result->addError(new Main\Error('Hand-out operation has no recipients'))
			: $result;
	}

	/**
	 * A document that did not reach its configuration carries nothing anybody could use: it is removed
	 * so that the next attempt starts from a clean pair instead of adding a second document to it. The
	 * blank stays - it belongs to the template.
	 */
	private function rollback(Main\Result $result, int $documentId): Main\Result
	{
		$rollbackResult = $this->documentService->rollbackNewDocument($documentId);
		if (!$rollbackResult->isSuccess())
		{
			$result->addErrors($rollbackResult->getErrors());

			return $result;
		}
		$this->deleteOwnedBlank($result);

		return $result;
	}

	private function deleteOwnedBlank(Main\Result $result): void
	{
		if ($this->ownedBlankId === null)
		{
			return;
		}
		if ($this->ownedBlockIds !== [])
		{
			$blocksResult = $this->blockRepository->deleteByIds($this->ownedBlockIds);
			if (!$blocksResult->isSuccess())
			{
				$result->addErrors($blocksResult->getErrors());
			}
			$this->ownedBlockIds = [];
		}

		$blankResult = $this->blankRepository->delete($this->ownedBlankId);
		if (!$blankResult->isSuccess())
		{
			$result->addErrors($blankResult->getErrors());
		}
		$this->ownedBlankId = null;
	}

	private function deleteOwnedFiles(Main\Result $result): void
	{
		if ($this->ownedFileIds === [])
		{
			return;
		}

		$deleteResult = $this->fileRepository->deleteByIds($this->ownedFileIds);
		if (!$deleteResult->isSuccess())
		{
			$result->addErrors($deleteResult->getErrors());
		}
		$this->ownedFileIds = [];
	}
}
