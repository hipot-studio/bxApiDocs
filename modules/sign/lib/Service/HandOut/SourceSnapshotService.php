<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Main\Web\Json;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Internal\DocumentTable;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\Source;
use Bitrix\Sign\Repository;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Integration\CRM;
use Bitrix\Sign\Operation\Placeholder\GetPlaceholdersFromDocument;
use Bitrix\Sign\Service\Api\Document\ApiDocumentPlaceholderService;
use Bitrix\Sign\Service\Placeholder\FieldAlias;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\FieldType;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\BlockType;
use Bitrix\Sign\Type\BlockCode;

class SourceSnapshotService
{
	private const MAX_SNAPSHOT_BYTES = 60000;

	private readonly Repository\DocumentRepository $documentRepository;
	private readonly Repository\BlankRepository $blankRepository;
	private readonly Repository\BlockRepository $blockRepository;
	private readonly DocumentFieldSnapshotService $documentFieldSnapshotService;
	private readonly Repository\MemberRepository $memberRepository;

	public function __construct(
		?Repository\DocumentRepository $documentRepository = null,
		?Repository\BlankRepository $blankRepository = null,
		?Repository\BlockRepository $blockRepository = null,
		?DocumentFieldSnapshotService $documentFieldSnapshotService = null,
		?Repository\MemberRepository $memberRepository = null,
		private readonly ?ApiDocumentPlaceholderService $placeholderApiService = null,
	)
	{
		$container = Container::instance();
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->blankRepository = $blankRepository ?? $container->getBlankRepository();
		$this->blockRepository = $blockRepository ?? $container->getBlockRepository();
		$this->documentFieldSnapshotService = $documentFieldSnapshotService ?? new DocumentFieldSnapshotService();
		$this->memberRepository = $memberRepository ?? $container->getMemberRepository();
	}

	/**
	 * Captures files and configuration outside the transaction that will attach them to a hand-out.
	 *
	 * @param int[] $documentIds
	 * @return Main\Result data: `sources` - prepared immutable sources
	 */
	public function capture(array $documentIds, int $authorId): Main\Result
	{
		$result = new Main\Result();
		$documentIds = $this->normalizeIds($documentIds);
		if ($authorId < 1 || $documentIds === [])
		{
			return $result->addError(new Main\Error('Current documents are not set'));
		}

		$preparation = $this->prepareCurrentCapture($documentIds, $authorId);
		if (!$preparation->isSuccess())
		{
			return $result->addErrors($preparation->getErrors());
		}
		$contexts = $preparation->getData()['contexts'];
		$sources = [];
		foreach ($documentIds as $position => $documentId)
		{
			$sourceResult = $this->captureDocument($documentId, $authorId, $position, $contexts[$documentId]);
			if (!$sourceResult->isSuccess())
			{
				$this->release($sources);

				return $result->addErrors($sourceResult->getErrors());
			}

			$source = $sourceResult->getData()['source'] ?? null;
			if (!$source instanceof Source)
			{
				$this->release($sources);

				return $result->addError(new Main\Error('Current document snapshot is missing'));
			}
			$sources[] = $source;
		}

		return $result->setData(['sources' => $sources]);
	}

	/** @param list<int> $templateIds */
	public function captureTemplates(array $templateIds, int $authorId): Main\Result
	{
		$result = new Main\Result();
		$templateIds = $this->normalizeIds($templateIds);
		if ($authorId < 1 || $templateIds === [])
		{
			return $result->addError(new Main\Error('Hand-out templates are not set'));
		}

		try
		{
			$documentsByTemplate = [];
			foreach ($this->documentRepository->getByTemplateIds(...$templateIds) as $document)
			{
				$documentsByTemplate[$document->templateId][] = $document;
			}
			$contexts = [];
			$blankIds = [];
			foreach ($templateIds as $templateId)
			{
				$carrier = $documentsByTemplate[$templateId][0] ?? null;
				if ($carrier === null || $carrier->getId() < 1)
				{
					return $result->addError(new Main\Error('Hand-out template document is unavailable'));
				}

				$sourceDocument = $this->findTemplateCrmSource($documentsByTemplate[$templateId] ?? [], $templateId);
				$contexts[$templateId] = [$carrier, $sourceDocument];
				if ($sourceDocument !== null && $carrier->blankId !== null)
				{
					$blankIds[] = $carrier->blankId;
				}
			}
			$blanks = [];
			foreach ($this->blankRepository->getByIds(array_values(array_unique($blankIds)))->toArray() as $blank)
			{
				$blanks[$blank->getId()] = $blank;
			}
			$blocksByBlank = [];
			$documentUids = [];
			foreach ($templateIds as $templateId)
			{
				[$carrier, $sourceDocument] = $contexts[$templateId];
				$blank = null;
				$blocks = [];
				if ($sourceDocument !== null && $carrier->blankId !== null)
				{
					$blank = $blanks[$carrier->blankId] ?? null;
					if ($blank !== null)
					{
						$blocksByBlank[$carrier->blankId] ??= $this->serializeBlocks(
							$this->blockRepository->getCollectionByBlankId($carrier->blankId)->toArray(),
						);
						$blocks = $blocksByBlank[$carrier->blankId];
						if ($blank->hasPlaceholders && (string)$carrier->uid !== '')
						{
							$documentUids[$carrier->uid] = $carrier->uid;
						}
					}
				}
				$contexts[$templateId] = [$carrier, $sourceDocument, $blank, $blocks];
			}

			$placeholderLists = [];
			if ($documentUids !== [])
			{
				$placeholderLists = ($this->placeholderApiService
					?? Container::instance()->getApiDocumentPlaceholderService())->getLists(array_values($documentUids));
				foreach ($documentUids as $uid)
				{
					$response = $placeholderLists[$uid] ?? null;
					if ($response === null)
					{
						return $result->addError(new Main\Error('Placeholder response is missing'));
					}
					if (!$response->isSuccess())
					{
						return $result->addErrors($response->getErrors());
					}
				}
			}

			$sources = [];
			foreach ($templateIds as $position => $templateId)
			{
				[$carrier, $sourceDocument, $blank, $blocks] = $contexts[$templateId];
				$documentFields = [];
				if ($sourceDocument !== null && $blank !== null)
				{
					$requested = $this->collectRequestedFields(
						$carrier, $blank, $blocks, $placeholderLists[$carrier->uid]->list ?? [],
					);
					if (!$requested->isSuccess())
					{
						return $result->addErrors($requested->getErrors());
					}
					$fields = $this->documentFieldSnapshotService->capture(
						$sourceDocument, $requested->getData()['fieldNames'],
					);
					if (!$fields->isSuccess())
					{
						return $result->addErrors($fields->getErrors());
					}
					$documentFields = $fields->getData()['documentFields'];
				}

				$sources[] = new Source(
					handOutId: 0,
					sourceDocumentId: $carrier->getId(),
					position: $position,
					snapshot: [
						'kind' => 'template-filling',
						'filling' => ['version' => 1, 'documentFields' => $documentFields],
					],
					templateId: $templateId,
				);
			}
			$validation = $this->verifyTemplates($sources);
			if (!$validation->isSuccess())
			{
				return $validation;
			}

			return $result->setData(['sources' => $sources]);
		}
		catch (\Throwable)
		{
			return $result->addError(new Main\Error('Unable to capture hand-out template fields'));
		}
	}

	/** @param list<Item\Document> $documents */
	private function findTemplateCrmSource(array $documents, int $templateId): ?Item\Document
	{
		if (!Main\Loader::includeModule('crm'))
		{
			return null;
		}

		$pairs = [];
		foreach ($documents as $document)
		{
			if (
				$document->templateId !== $templateId
				|| (int)$document->createdFromDocumentId > 0
				|| $document->creationSourceType === CreationSourceType::HAND_OUT
				|| !DocumentScenario::isB2eScenarioByDocument($document)
				|| $document->entityTypeId !== \CCrmOwnerType::SmartB2eDocument
				|| (int)$document->entityId < 1
			)
			{
				continue;
			}
			$pairs[$document->entityTypeId . ':' . $document->entityId] = $document;
		}

		return count($pairs) === 1 ? reset($pairs) : null;
	}

	/** @param list<Source> $sources */
	public function verifyTemplates(array $sources): Main\Result
	{
		$result = new Main\Result();
		$templateIds = [];
		try
		{
			foreach ($sources as $position => $source)
			{
				$filling = $source->snapshot['filling'] ?? null;
				if (
					!$source->isTemplateFilling()
					|| $source->sourceDocumentId < 1
					|| (int)$source->templateId < 1
					|| $source->position !== $position
					|| isset($templateIds[$source->templateId])
					|| array_keys($source->snapshot) !== ['kind', 'filling']
					|| !is_array($filling)
					|| array_keys($filling) !== ['version', 'documentFields']
					|| $filling['version'] !== 1
					|| !is_array($filling['documentFields'])
				)
				{
					return $result->addError(new Main\Error('Invalid hand-out template filling'));
				}
				foreach ($filling['documentFields'] as $key => $value)
				{
					if (!is_string($key) || ($value !== null && !is_string($value)))
					{
						return $result->addError(new Main\Error('Invalid hand-out document field'));
					}
				}
				if (strlen(Json::encode($source->snapshot, 0)) > self::MAX_SNAPSHOT_BYTES)
				{
					return $result->addError(new Main\Error('Current document snapshot is too large'));
				}
				$templateIds[$source->templateId] = true;
			}
		}
		catch (\Throwable)
		{
			return $result->addError(new Main\Error('Unable to encode hand-out template filling'));
		}

		return $sources === []
			? $result->addError(new Main\Error('Hand-out template fillings are empty'))
			: $result;
	}

	/**
	 * Captures the immutable document context without copying files. The result is verified again after
	 * the acceptance locks have been taken.
	 *
	 * @param int[] $documentIds
	 */
	public function captureClaims(array $documentIds, int $authorId): Main\Result
	{
		$documentIds = $this->normalizeIds($documentIds);
		$state = $this->loadClaimState($documentIds);
		$claims = [];
		foreach ($documentIds as $documentId)
		{
			$document = $state['documents'][$documentId] ?? null;
			$blank = $document?->blankId === null ? null : ($state['blanks'][$document->blankId] ?? null);
			if (!$this->isClaimable($document, $blank, $authorId))
			{
				return (new Main\Result())->addError(new Main\Error('Current B2E document is unavailable'));
			}
			$blocks = $state['blocks'][$document->blankId] ?? [];
			$claims[$documentId] = $this->makeFingerprint(
				$document, $blank, $blocks, $state['companySides'][$documentId] ?? null,
			);
		}

		return (new Main\Result())->setData(['claims' => $claims]);
	}

	/** @param array<int, string> $claims */
	public function verifyClaims(array $claims, int $authorId): Main\Result
	{
		$documentIds = $this->normalizeIds(array_keys($claims));
		$state = $this->loadClaimState($documentIds);
		foreach ($claims as $documentId => $fingerprint)
		{
			$document = $state['documents'][(int)$documentId] ?? null;
			$blank = $document?->blankId === null ? null : ($state['blanks'][$document->blankId] ?? null);
			if (!$this->isClaimable($document, $blank, $authorId))
			{
				return (new Main\Result())->addError(new Main\Error('Current B2E document is unavailable'));
			}
			$blocks = $state['blocks'][$document->blankId] ?? [];
			$currentFingerprint = $this->makeFingerprint(
				$document, $blank, $blocks, $state['companySides'][$documentId] ?? null,
			);
			if (!hash_equals($fingerprint, $currentFingerprint))
			{
				return (new Main\Result())->addError(new Main\Error(
					'Current document changed while accepting the hand-out',
					'SIGN_HAND_OUT_SOURCE_CHANGED',
				));
			}
		}

		return new Main\Result();
	}

	/**
	 * @param list<int> $documentIds
	 *
	 * @return array{
	 *     documents: array<int, Item\Document>,
	 *     blanks: array<int, Item\Blank>,
	 *     blocks: array<int, array<int, array<string, mixed>>>,
	 *     companySides: array<int, array|null>
	 * }
	 */
	private function loadClaimState(array $documentIds): array
	{
		$documents = [];
		$blankIds = [];
		foreach ($this->documentRepository->listByIds($documentIds) as $document)
		{
			$documents[$document->getId()] = $document;
			if ($document->blankId !== null)
			{
				$blankIds[] = $document->blankId;
			}
		}
		$blankIds = array_values(array_unique($blankIds));
		$blanks = [];
		foreach ($this->blankRepository->getByIds($blankIds)->toArray() as $blank)
		{
			$blanks[$blank->getId()] = $blank;
		}
		$blocks = [];
		foreach ($this->blockRepository->getCollectionsByBlankIds($blankIds) as $blankId => $collection)
		{
			$blocks[$blankId] = $this->serializeBlocks($collection->toArray());
		}

		$members = [];
		foreach ($this->memberRepository->listByDocumentIdListAndRoles($documentIds, [Role::ASSIGNEE], false) as $member)
		{
			$current = $members[$member->documentId] ?? null;
			if ($current === null || $member->id < $current->id)
			{
				$members[$member->documentId] = $member;
			}
		}
		$companySides = [];
		foreach ($members as $documentId => $member)
		{
			$companySides[$documentId] = $this->serializeCompanySide($member);
		}

		return ['documents' => $documents, 'blanks' => $blanks, 'blocks' => $blocks, 'companySides' => $companySides];
	}

	/**
	 * Verifies the complete source fingerprint under the transaction and row locks owned by the caller.
	 *
	 * @param list<Source> $sources
	 */
	public function verifyCurrent(array $sources, bool $documentsAreLocked = false): Main\Result
	{
		$result = new Main\Result();
		if ($sources === [])
		{
			return $result->addError(new Main\Error('Current document snapshots are empty'));
		}

		$documentIds = array_map(static fn(Source $source): int => $source->sourceDocumentId, $sources);
		$documents = $documentsAreLocked
			? array_values(array_filter(array_map($this->documentRepository->getById(...), $documentIds)))
			: $this->lockSourceDocuments($documentIds);
		$actual = [];
		foreach ($documents as $document)
		{
			$actual[$document->getId()] = $document;
		}

		foreach ($sources as $source)
		{
			$document = $actual[$source->sourceDocumentId] ?? null;
			$blank = $document?->blankId === null ? null : $this->blankRepository->getById($document->blankId);
			$blocks = $document?->blankId === null
				? []
				: $this->serializeBlocks($this->blockRepository->getCollectionByBlankId($document->blankId)->toArray());
			if (
				$document === null
				|| $blank === null
				|| !is_string($source->snapshot['fingerprint'] ?? null)
				|| $this->makeFingerprint(
					$document, $blank, $blocks, $this->readCompanySide($document),
				) !== $source->snapshot['fingerprint']
			)
			{
				return $result->addError(new Main\Error(
					'Current document changed while accepting the hand-out',
					'SIGN_HAND_OUT_SOURCE_CHANGED',
				));
			}
		}

		return $result;
	}

	/**
	 * @param list<int> $documentIds
	 * @return list<Item\Document>
	 */
	protected function lockSourceDocuments(array $documentIds): array
	{
		sort($documentIds, SORT_NUMERIC);
		$connection = DocumentTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$rows = $connection->query(
			'SELECT ' . $sqlHelper->quote('ID')
			. ' FROM ' . $sqlHelper->quote(DocumentTable::getTableName())
			. ' WHERE ' . $sqlHelper->quote('ID') . ' IN (' . implode(',', $documentIds) . ')'
			. ' ORDER BY ' . $sqlHelper->quote('ID')
			. ' FOR UPDATE',
		)->fetchAll();

		$documents = [];
		foreach ($rows as $row)
		{
			$document = $this->documentRepository->getById((int)$row['ID']);
			if ($document !== null)
			{
				$documents[] = $document;
			}
		}

		return $documents;
	}

	/**
	 * @param list<Source> $sources
	 */
	public function release(array $sources): void
	{
		$fileIds = [];
		foreach ($sources as $source)
		{
			foreach ($source->snapshot['files'] ?? [] as $file)
			{
				$fileId = (int)($file['fileId'] ?? 0);
				if ($fileId > 0)
				{
					$fileIds[$fileId] = true;
				}
			}
			foreach ($source->snapshot['blocks'] ?? [] as $block)
			{
				$fileId = (int)($block['data']['fileId'] ?? 0);
				if (($block['type'] ?? null) === BlockType::IMAGE && $fileId > 0)
				{
					$fileIds[$fileId] = true;
				}
			}
		}

		foreach (array_keys($fileIds) as $fileId)
		{
			$this->deleteFile($fileId);
		}
	}

	/** @param list<int> $documentIds */
	private function prepareCurrentCapture(array $documentIds, int $authorId): Main\Result
	{
		$result = new Main\Result();
		try
		{
			$documents = [];
			$blankIds = [];
			foreach ($this->documentRepository->listByIds($documentIds) as $document)
			{
				$documents[$document->getId()] = $document;
				if ($document->blankId !== null)
				{
					$blankIds[] = $document->blankId;
				}
			}
			$blanks = [];
			foreach ($this->blankRepository->getByIds(array_values(array_unique($blankIds)))->toArray() as $blank)
			{
				$blanks[$blank->getId()] = $blank;
			}
			$contexts = [];
			$documentUids = [];
			foreach ($documentIds as $documentId)
			{
				$document = $documents[$documentId] ?? null;
				$blank = $document?->blankId === null ? null : ($blanks[$document->blankId] ?? null);
				if (!$this->isClaimable($document, $blank, $authorId))
				{
					return $result->addError(new Main\Error('Current B2E document is unavailable'));
				}
				foreach ($blank->fileCollection as $file)
				{
					if ($file?->id === null)
					{
						return $result->addError(new Main\Error('Current document file is unavailable'));
					}
				}
				$contexts[$documentId] = [
					'uid' => $document->uid,
					'blankId' => $document->blankId,
					'hasPlaceholders' => $blank->hasPlaceholders,
					'placeholders' => [],
				];
				if ($blank->hasPlaceholders && (string)$document->uid !== '')
				{
					$documentUids[$document->uid] = $document->uid;
				}
			}

			$placeholderLists = [];
			if ($documentUids !== [])
			{
				$placeholderLists = ($this->placeholderApiService
					?? Container::instance()->getApiDocumentPlaceholderService())->getLists(array_values($documentUids));
				foreach ($documentUids as $uid)
				{
					$response = $placeholderLists[$uid] ?? null;
					if ($response === null)
					{
						return $result->addError(new Main\Error('Placeholder response is missing'));
					}
					if (!$response->isSuccess())
					{
						return $result->addErrors($response->getErrors());
					}
				}
			}
			foreach ($contexts as &$context)
			{
				if ($context['hasPlaceholders'] && (string)$context['uid'] !== '')
				{
					$context['placeholders'] = $placeholderLists[$context['uid']]->list;
				}
			}
			unset($context);

			return $result->setData(['contexts' => $contexts]);
		}
		catch (\Throwable)
		{
			return $result->addError(new Main\Error('Unable to capture current document placeholders'));
		}
	}

	/** @param array{uid: ?string, blankId: int, hasPlaceholders: bool, placeholders: array} $context */
	private function captureDocument(int $documentId, int $authorId, int $position, array $context): Main\Result
	{
		$result = new Main\Result();
		$files = [];
		$snapshotBlocks = [];
		try
		{
			$document = $this->documentRepository->getById($documentId);
			if (
				$document === null
				|| !$this->hasDocumentAccess($document, $authorId)
				|| $document->blankId === null
				|| !DocumentScenario::isB2eScenarioByDocument($document)
				|| !in_array($document->status, DocumentStatus::getEditable(), true)
			)
			{
				return $result->addError(new Main\Error('Current B2E document is unavailable'));
			}

			if ($document->uid !== $context['uid'] || $document->blankId !== $context['blankId'])
			{
				return $result->addError(new Main\Error(
					'Current document changed while capturing the hand-out',
					'SIGN_HAND_OUT_SOURCE_CHANGED',
				));
			}
			$blank = $this->blankRepository->getById($document->blankId);
			if ($blank !== null && $blank->hasPlaceholders !== $context['hasPlaceholders'])
			{
				return $result->addError(new Main\Error(
					'Current document changed while capturing the hand-out',
					'SIGN_HAND_OUT_SOURCE_CHANGED',
				));
			}
			if ($blank?->fileCollection === null || $blank->fileCollection->empty())
			{
				return $result->addError(new Main\Error('Current document has no files'));
			}

			foreach ($blank->fileCollection as $file)
			{
				if ($file?->id === null)
				{
					$this->releaseFiles($files);

					return $result->addError(new Main\Error('Current document file is unavailable'));
				}

				$clonedFileId = $this->cloneFile($file->id);
				if ($clonedFileId === null)
				{
					$this->releaseFiles($files);

					return $result->addError(new Main\Error('Unable to capture current document file'));
				}
				$files[] = [
					'fileId' => $clonedFileId,
					'name' => $file->name,
					'type' => $file->type,
					'isImage' => $file->isImage,
				];
			}

			$blocks = $this->serializeBlocks($this->blockRepository->getCollectionByBlankId($document->blankId)->toArray());
			$companySide = $this->readCompanySide($document);
			$fingerprint = $this->makeFingerprint($document, $blank, $blocks, $companySide);
			$blockFilesResult = $this->cloneBlockFiles($blocks);
			if (!$blockFilesResult->isSuccess())
			{
				$this->releaseFiles($files);

				return $result->addErrors($blockFilesResult->getErrors());
			}
			$snapshotBlocks = $blockFilesResult->getData()['blocks'];
			$requestedFieldsResult = $this->collectRequestedFields($document, $blank, $blocks, $context['placeholders']);
			if (!$requestedFieldsResult->isSuccess())
			{
				$this->releaseSnapshotFiles($files, $snapshotBlocks);

				return $result->addErrors($requestedFieldsResult->getErrors());
			}
			$fieldsResult = $this->documentFieldSnapshotService->capture(
				$document, $requestedFieldsResult->getData()['fieldNames'],
			);
			if (!$fieldsResult->isSuccess())
			{
				$this->releaseSnapshotFiles($files, $snapshotBlocks);

				return $result->addErrors($fieldsResult->getErrors());
			}
			$snapshot = [
				'kind' => 'document',
				'filling' => [
					'version' => 1,
					'companySide' => $companySide,
					'documentFields' => $fieldsResult->getData()['documentFields'],
				],
				'document' => $this->serializeDocument($document),
				'context' => [
					'entityType' => $document->entityType,
					'entityTypeId' => $document->entityTypeId,
					'entityId' => $document->entityId,
				],
				'blank' => [
					'title' => $blank->title,
					'scenario' => $blank->scenario,
					'hasPlaceholders' => $blank->hasPlaceholders,
				],
				'files' => $files,
				'blocks' => $snapshotBlocks,
				'fingerprint' => $fingerprint,
			];
			$currentDocument = $this->documentRepository->getById($documentId);
			$currentBlank = $currentDocument?->blankId === null
				? null
				: $this->blankRepository->getById($currentDocument->blankId);
			$currentBlocks = $currentDocument?->blankId === null
				? []
				: $this->serializeBlocks(
					$this->blockRepository->getCollectionByBlankId($currentDocument->blankId)->toArray(),
				);
			if (
				$currentDocument === null
				|| $currentBlank === null
				|| $this->makeFingerprint(
					$currentDocument, $currentBlank, $currentBlocks, $this->readCompanySide($currentDocument),
				) !== $fingerprint
			)
			{
				$this->releaseSnapshotFiles($files, $snapshotBlocks);

				return $result->addError(new Main\Error(
					'Current document changed while capturing the hand-out',
					'SIGN_HAND_OUT_SOURCE_CHANGED',
				));
			}
			if (strlen(Json::encode($snapshot, 0)) > self::MAX_SNAPSHOT_BYTES)
			{
				$this->releaseSnapshotFiles($files, $snapshotBlocks);

				return $result->addError(new Main\Error('Current document snapshot is too large'));
			}

			return $result->setData(['source' => new Source(
				handOutId: 0,
				sourceDocumentId: $documentId,
				position: $position,
				snapshot: $snapshot,
				templateId: $document->templateId,
			)]);
		}
		catch (\Throwable)
		{
			$this->releaseSnapshotFiles($files, $snapshotBlocks);

			return $result->addError(new Main\Error('Unable to capture current document'));
		}
	}

	/**
	 * @param list<array<string, mixed>> $blocks
	 * @return Main\Result data: `blocks`
	 */
	private function cloneBlockFiles(array $blocks): Main\Result
	{
		$result = new Main\Result();
		$clonedFileIds = [];
		try
		{
			foreach ($blocks as &$block)
			{
				$fileId = (int)($block['data']['fileId'] ?? 0);
				if (($block['type'] ?? null) !== BlockType::IMAGE || $fileId < 1)
				{
					continue;
				}

				$clonedFileId = $this->cloneFile($fileId);
				if ($clonedFileId === null)
				{
					foreach ($clonedFileIds as $ownedFileId)
					{
						$this->deleteFile($ownedFileId);
					}

					return $result->addError(new Main\Error('Unable to capture current document block file'));
				}
				$clonedFileIds[] = $clonedFileId;
				$block['data']['fileId'] = $clonedFileId;
			}
		}
		catch (\Throwable $exception)
		{
			foreach ($clonedFileIds as $ownedFileId)
			{
				$this->deleteFile($ownedFileId);
			}

			throw $exception;
		}
		unset($block);

		return $result->setData(['blocks' => $blocks]);
	}

	private function readCompanySide(Item\Document $document): ?array
	{
		$side = $this->memberRepository->getByDocumentIdWithRole($document->getId(), Role::ASSIGNEE);

		return $this->serializeCompanySide($side);
	}

	private function serializeCompanySide(?Item\Member $side): ?array
	{
		if ($side === null)
		{
			return null;
		}

		return [
			'presetId' => $side->presetId,
			'representativeType' => match ($side->entityType)
			{
				EntityType::ROLE => 'role',
				EntityType::USER, EntityType::COMPANY => 'user',
				default => null,
			},
		];
	}

	private function collectRequestedFields(
		Item\Document $document,
		Item\Blank $blank,
		array $blocks,
		?array $placeholders = null,
	): Main\Result
	{
		$fieldNames = [];
		foreach ($blocks as $block)
		{
			$code = $block['data']['field'] ?? null;
			if (
				!is_string($code)
				|| !str_starts_with($code, 'SMART_B2E_DOC_')
				|| !in_array($block['code'], [
					BlockCode::REFERENCE, BlockCode::MY_REFERENCE, BlockCode::B2E_REFERENCE, BlockCode::B2E_MY_REFERENCE,
				], true)
			)
			{
				continue;
			}
			$type = $this->getBlockFieldType($code);
			if ($type !== null)
			{
				$fieldNames[] = NameHelper::create($block['code'], $type, (int)$block['party'], $code);
				if ($type === FieldType::ADDRESS)
				{
					foreach ([
						'ADDRESS_1', 'ADDRESS_2', 'CITY', 'POSTAL_CODE', 'REGION', 'PROVINCE', 'COUNTRY',
					] as $subfield)
					{
						$fieldNames[] = NameHelper::create($block['code'], $type, (int)$block['party'], $code, $subfield);
					}
				}
			}
		}
		if ($blank->hasPlaceholders && (string)$document->uid !== '')
		{
			if ($placeholders === null)
			{
				$operation = new GetPlaceholdersFromDocument($document->uid, $this->placeholderApiService);
				$result = $operation->launch();
				if (!$result->isSuccess())
				{
					return $result;
				}
				$placeholders = $operation->getPlaceholders();
			}
			$container = Container::instance();
			$resolver = $container->getAliasRoleResolver();
			$context = FieldAlias\AliasContext::fromDocument($document, $resolver);
			foreach ($placeholders as $placeholder)
			{
				if (!is_string($placeholder) || !str_starts_with($placeholder, 'Doc.'))
				{
					continue;
				}
				$fieldName = $container->getFieldAliasService()->toFieldName(
					$placeholder, $resolver->resolveContextByAlias($context, $placeholder),
				);
				if ($fieldName !== null)
				{
					$fieldNames[] = $fieldName;
				}
			}
		}

		return (new Main\Result())->setData(['fieldNames' => array_values(array_unique($fieldNames))]);
	}

	protected function getBlockFieldType(string $code): ?string
	{
		if (!Main\Loader::includeModule('crm'))
		{
			return null;
		}
		$description = (new CRM\FieldCode($code))->getDescription();
		$type = $description['TYPE'] ?? null;

		return is_string($type)
			? Container::instance()->getDocumentFieldService()->convertCrmFieldType($type)
			: null;
	}

	/** @return array<string, mixed> */
	private function serializeDocument(Item\Document $document): array
	{
		return [
			'id' => $document->getId(),
			'blankId' => $document->blankId,
			'version' => $document->version,
			'scenario' => $document->scenario,
			'parties' => $document->parties,
			'title' => $document->title,
			'langId' => $document->langId,
			'companyEntityId' => $document->companyEntityId,
			'companyUid' => $document->companyUid,
			'representativeId' => $document->representativeId,
			'scheme' => $document->scheme,
			'regionDocumentType' => $document->regionDocumentType,
			'externalId' => $document->externalId,
			'externalDateCreate' => $document->externalDateCreate?->getTimestamp(),
			'externalIdSourceType' => $document->externalIdSourceType?->value,
			'externalDateCreateSourceType' => $document->externalDateCreateSourceType?->value,
			'providerCode' => $document->providerCode,
			'hcmLinkCompanyId' => $document->hcmLinkCompanyId,
			'hcmLinkDateSettingId' => $document->hcmLinkDateSettingId,
			'hcmLinkExternalIdSettingId' => $document->hcmLinkExternalIdSettingId,
			'hcmLinkDocumentTypeSettingId' => $document->hcmLinkDocumentTypeSettingId,
			'entityType' => $document->entityType,
			'entityTypeId' => $document->entityTypeId,
			'entityId' => $document->entityId,
		];
	}

	/**
	 * @param list<array<string, mixed>> $blocks
	 */
	private function makeFingerprint(
		Item\Document $document,
		Item\Blank $blank,
		array $blocks,
		?array $companySide,
	): string
	{
		$files = [];
		foreach ($blank->fileCollection ?? [] as $file)
		{
			$files[] = [
				'id' => $file?->id,
				'name' => $file?->name,
				'type' => $file?->type,
				'isImage' => $file?->isImage,
			];
		}

		return hash('sha256', Json::encode([
			'companySide' => $companySide,
			'document' => $this->serializeDocument($document),
			'blank' => [
				'id' => $blank->id,
				'title' => $blank->title,
				'scenario' => $blank->scenario,
				'hasPlaceholders' => $blank->hasPlaceholders,
			],
			'files' => $files,
			'blocks' => $blocks,
		], 0));
	}

	protected function hasDocumentAccess(Item\Document $document, int $authorId): bool
	{
		return (new AccessController($authorId))->checkByItem(
			ActionDictionary::ACTION_B2E_DOCUMENT_READ,
			$document,
		);
	}

	private function isClaimable(?Item\Document $document, ?Item\Blank $blank, int $authorId): bool
	{
		return $document !== null
			&& $blank?->fileCollection !== null
			&& !$blank->fileCollection->empty()
			&& $this->hasDocumentAccess($document, $authorId)
			&& DocumentScenario::isB2eScenarioByDocument($document)
			&& in_array($document->status, DocumentStatus::getEditable(), true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeBlock(Item\Block $block): array
	{
		return [
			'id' => $block->id,
			'party' => $block->party,
			'type' => $block->type,
			'code' => $block->code,
			'position' => $block->position === null ? null : get_object_vars($block->position),
			'data' => $block->data,
			'style' => $block->style === null ? null : get_object_vars($block->style),
			'role' => $block->role,
		];
	}

	/**
	 * @param list<Item\Block> $blocks
	 * @return list<array<string, mixed>>
	 */
	private function serializeBlocks(array $blocks): array
	{
		$serialized = array_map($this->serializeBlock(...), $blocks);
		usort(
			$serialized,
			static fn(array $left, array $right): int => (int)$left['id'] <=> (int)$right['id'],
		);

		return $serialized;
	}

	/**
	 * @param list<array<string, mixed>> $files
	 */
	private function releaseFiles(array $files): void
	{
		foreach ($files as $file)
		{
			$this->deleteFile((int)$file['fileId']);
		}
	}

	/**
	 * @param list<array<string, mixed>> $files
	 * @param list<array<string, mixed>> $blocks
	 */
	private function releaseSnapshotFiles(array $files, array $blocks): void
	{
		$this->releaseFiles($files);
		foreach ($blocks as $block)
		{
			$fileId = (int)($block['data']['fileId'] ?? 0);
			if (($block['type'] ?? null) === BlockType::IMAGE && $fileId > 0)
			{
				$this->deleteFile($fileId);
			}
		}
	}

	protected function cloneFile(int $fileId): ?int
	{
		$clonedFileId = (int)\CFile::CloneFile($fileId);

		return $clonedFileId > 0 ? $clonedFileId : null;
	}

	protected function deleteFile(int $fileId): void
	{
		\CFile::Delete($fileId);
	}

	/**
	 * @param int[] $ids
	 * @return list<int>
	 */
	private function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $id): bool => $id > 0,
		)));
	}
}
