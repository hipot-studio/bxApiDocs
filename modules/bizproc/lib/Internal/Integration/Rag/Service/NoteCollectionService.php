<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Rag\Service;

use Bitrix\Bizproc\Internal\Integration\Rag\Dto\NoteCollectionDto;
use Bitrix\Bizproc\Internal\Integration\Rag\Exception\NoteUnavailableException;
use Bitrix\Main\Loader;
use Bitrix\Note\Public\Provider\CollectionProvider;
use Bitrix\Note\Public\Provider\DocumentProvider;
use Bitrix\Note\Public\Exceptions\ObjectUnavailableInterface;
use Bitrix\Note\Public\Service\AccessService;

class NoteCollectionService
{
	private const REQUIRED_METHODS = [
		CollectionProvider::class => ['getById', 'mapCollectionForCurrentUser'],
		DocumentProvider::class => ['getForRead'],
		AccessService::class => ['canAccess', 'canViewCollection'],
	];

	public function isAvailable(): bool
	{
		if (!Loader::includeModule('note') || !interface_exists(ObjectUnavailableInterface::class))
		{
			return false;
		}

		foreach (self::REQUIRED_METHODS as $class => $methods)
		{
			foreach ($methods as $method)
			{
				if (!method_exists($class, $method))
				{
					return false;
				}
			}
		}

		return true;
	}

	public function getAvailableCollection(int $collectionId): ?NoteCollectionDto
	{
		if (!$this->isAvailable())
		{
			throw new NoteUnavailableException();
		}

		$collectionProvider = new CollectionProvider();
		$collection = $collectionProvider->getById($collectionId);
		if ($collection === null || $collection->getIsArchived() || !AccessService::canAccess() || !AccessService::canViewCollection($collectionId))
		{
			return null;
		}

		$collectionInfo = $collectionProvider->mapCollectionForCurrentUser($collection);
		$mainDocumentId = (int)($collectionInfo['mainDocumentId'] ?? 0);
		try
		{
			$description = $mainDocumentId > 0
				? (new DocumentProvider())->getForRead($mainDocumentId)->markdown
				: ''
			;
		}
		catch (ObjectUnavailableInterface)
		{
			return null;
		}

		return new NoteCollectionDto((string)$collection->getName(), $description);
	}
}
