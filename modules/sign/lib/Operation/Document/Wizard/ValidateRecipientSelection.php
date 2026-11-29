<?php

namespace Bitrix\Sign\Operation\Document\Wizard;

use Bitrix\Main;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Access\Service\SelectorSourceAccessService;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Document\TemplateCollection;
use Bitrix\Sign\Item\Hr\EntitySelector\Entity;
use Bitrix\Sign\Item\Hr\EntitySelector\EntityCollection;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Sign\Document\Template\AccessService as TemplateAccessService;
use Bitrix\Sign\Type\Hr\EntitySelector\EntityType;

final class ValidateRecipientSelection
{
	public const ERROR_ACCESS_DENIED = 'SIGN_WIZARD_RECIPIENTS_ACCESS_DENIED';
	public const ERROR_INVALID = 'SIGN_WIZARD_RECIPIENTS_INVALID';

	private const MAX_SOURCE_COUNT = 100;
	private const MAX_CONTEXT_COUNT = 100;

	public function __construct(
		private readonly SelectorSourceAccessService $sourceAccessService,
		private readonly DocumentRepository $documentRepository,
		private readonly TemplateRepository $templateRepository,
		private readonly TemplateAccessService $templateAccessService,
		private readonly ?AccessController $accessController = null,
	)
	{
	}

	/**
	 * @param array<array{entityType: string, entityId: int|string}> $signers
	 * @param array<array{entityType: string, entityId: int|string}> $recipients
	 * @param int[] $documentIds
	 * @param int[] $templateIds
	 */
	public function validate(
		array $signers,
		array $recipients,
		array $documentIds,
		array $templateIds,
		int $currentUserId,
		bool $enabled = true,
	): Main\Result
	{
		if ($currentUserId <= 0)
		{
			return $this->accessDeniedResult();
		}

		$activeSourceCount = count($signers) + ($enabled ? count($recipients) : 0);
		if ($activeSourceCount > self::MAX_SOURCE_COUNT)
		{
			return $this->invalidResult();
		}

		$signerEntities = $this->createEntityCollection($signers);
		$recipientEntities = $enabled
			? $this->createEntityCollection($recipients)
			: new EntityCollection();
		if ($signerEntities === null || $recipientEntities === null)
		{
			return $this->invalidResult();
		}

		$documentIds = $this->normalizeIds($documentIds);
		$templateIds = $this->normalizeIds($templateIds);
		if ($documentIds === null || $templateIds === null)
		{
			return $this->invalidResult();
		}

		if (($documentIds === []) === ($templateIds === []))
		{
			return $this->invalidResult();
		}

		$accessController = $this->accessController ?? new AccessController($currentUserId);
		$contextResult = $documentIds !== []
			? $this->validateDocuments($documentIds, $accessController)
			: $this->validateTemplates($templateIds, $accessController);
		if (!$contextResult->isSuccess())
		{
			return $contextResult;
		}

		$allSources = $this->mergeUniqueSources($signerEntities, $recipientEntities);
		$sourceAccessResult = $this->sourceAccessService->checkEntityCollection($allSources);
		if (!$sourceAccessResult->isSuccess())
		{
			return $this->accessDeniedResult();
		}

		return (new Main\Result())->setData([
			'signers' => $signerEntities,
			'recipients' => $recipientEntities,
			'documentIds' => $documentIds,
			'templateIds' => $templateIds,
		] + $contextResult->getData());
	}

	public function validateSigningAccess(Item\DocumentCollection $documents, int $currentUserId): Main\Result
	{
		if ($currentUserId <= 0)
		{
			return $this->accessDeniedResult();
		}

		$accessController = $this->accessController ?? new AccessController($currentUserId);
		foreach ($documents as $document)
		{
			if (!$accessController->checkByItem(ActionDictionary::ACTION_B2E_DOCUMENT_EDIT, $document))
			{
				return $this->accessDeniedResult();
			}
		}

		return new Main\Result();
	}

	private function createEntityCollection(array $selection): ?EntityCollection
	{
		if (!array_is_list($selection))
		{
			return null;
		}

		$entities = new EntityCollection();
		$seen = [];
		foreach ($selection as $item)
		{
			if (
				!is_array($item)
				|| !isset($item['entityType'], $item['entityId'])
				|| !is_string($item['entityType'])
				|| (!is_int($item['entityId']) && !is_string($item['entityId']))
			)
			{
				return null;
			}

			$entityId = (string)$item['entityId'];
			if (!preg_match('/^[1-9][0-9]*(?::F)?$/D', $entityId))
			{
				return null;
			}

			$entityType = EntityType::fromEntityIdAndType($entityId, $item['entityType']);
			if (
				$entityType === EntityType::Unknown
				|| (str_ends_with($entityId, ':F') && $entityType !== EntityType::FlatDepartment)
			)
			{
				return null;
			}

			$entity = Entity::createFromStrings($entityId, $item['entityType']);
			$sourceKey = $this->sourceKey($entity);
			if (!isset($seen[$sourceKey]))
			{
				$seen[$sourceKey] = true;
				$entities->add($entity);
			}
		}

		return $entities;
	}

	/**
	 * @param int[] $ids
	 * @return list<int>|null
	 */
	private function normalizeIds(array $ids): ?array
	{
		if (!array_is_list($ids) || count($ids) > self::MAX_CONTEXT_COUNT)
		{
			return null;
		}

		$normalized = [];
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0)
			{
				return null;
			}

			$normalized[$id] = true;
		}

		return array_keys($normalized);
	}

	/**
	 * @param list<int> $documentIds
	 */
	private function validateDocuments(array $documentIds, AccessController $accessController): Main\Result
	{
		$documents = $this->documentRepository->listByIds($documentIds);
		$documentsById = [];
		foreach ($documents as $document)
		{
			if ($document->id !== null)
			{
				$documentsById[$document->id] = $document;
			}
		}

		$hasAccessToEveryDocument = true;
		foreach ($documentIds as $documentId)
		{
			$document = $documentsById[$documentId] ?? null;
			if ($document === null)
			{
				$hasAccessToEveryDocument = false;

				continue;
			}

			$hasAccessToEveryDocument = $accessController->checkByItem(
				ActionDictionary::ACTION_B2E_DOCUMENT_READ,
				$document,
			) && $hasAccessToEveryDocument;
		}

		if (!$hasAccessToEveryDocument)
		{
			return $this->accessDeniedResult();
		}

		$orderedDocuments = new Item\DocumentCollection();
		foreach ($documentIds as $documentId)
		{
			$document = $documentsById[$documentId];
			$orderedDocuments->add($document);
		}

		return (new Main\Result())->setData(['documents' => $orderedDocuments]);
	}

	/**
	 * @param list<int> $templateIds
	 */
	private function validateTemplates(array $templateIds, AccessController $accessController): Main\Result
	{
		$templates = $this->templateRepository->getByIds($templateIds);
		$templatesById = $templates->mapWithIdKeys();
		$orderedTemplates = new TemplateCollection();
		foreach ($templateIds as $templateId)
		{
			$template = $templatesById[$templateId] ?? null;
			if (
				$template === null
				|| !$this->templateAccessService->hasAccessToRead($template, $accessController)
			)
			{
				return $this->accessDeniedResult();
			}

			$orderedTemplates->add($template);
		}

		return (new Main\Result())->setData(['templates' => $orderedTemplates]);
	}

	private function mergeUniqueSources(EntityCollection ...$collections): EntityCollection
	{
		$uniqueSources = new EntityCollection();
		$seen = [];
		foreach ($collections as $collection)
		{
			foreach ($collection as $entity)
			{
				$sourceKey = $this->sourceKey($entity);
				if (!isset($seen[$sourceKey]))
				{
					$seen[$sourceKey] = true;
					$uniqueSources->add($entity);
				}
			}
		}

		return $uniqueSources;
	}

	private function sourceKey(Entity $entity): string
	{
		$entityType = EntityType::getAll()[$entity->entityType->value];
		$entityId = $entity->entityType === EntityType::FlatDepartment
			? $entity->entityId . ':F'
			: (string)$entity->entityId;

		return $entityType . ':' . $entityId;
	}

	private function invalidResult(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error('Invalid recipient selection.', self::ERROR_INVALID));
	}

	private function accessDeniedResult(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error('Access denied.', self::ERROR_ACCESS_DENIED));
	}
}
