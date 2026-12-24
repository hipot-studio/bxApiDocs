<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\Internal\Entity\Application\App;
use Bitrix\Rest\Internal\Entity\Application\Embedding\Embedding;
use Bitrix\Rest\Internal\Entity\Application\Embedding\EmbeddingLanguage;
use Bitrix\Rest\Internal\Entity\Application\Embedding\EmbeddingLanguageCollection;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\EmbeddingRepository;
use Bitrix\Rest\Internal\Service\Embedding\EmbeddingOwnerResolver;
use Bitrix\Rest\Lang;

class ApplicationEmbeddingSaver
{
	public function __construct(
		private readonly EmbeddingRepository $embeddingRepository = new EmbeddingRepository(),
	)
	{
	}

	public function save(App $app, array $placements, array $titles): array
	{
		if ($placements === [])
		{
			return [];
		}

		$appId = (int)$app->getId();
		$handler = trim((string)$app->getUrl());
		$languages = new EmbeddingLanguageCollection();
		foreach ($this->resolveTitles($titles, (string)$app->getAppName()) as $languageId => $title)
		{
			$languages->add(new EmbeddingLanguage(0, (string)$languageId, $title));
		}
		$ownedEmbeddings = $this->embeddingRepository->getByOwner(
			EmbeddingOwnerResolver::MODULE_ID_REST,
			EmbeddingOwnerResolver::ENTITY_TYPE_APP,
			(string)$appId,
		);
		$storedEmbeddings = [];
		foreach ($ownedEmbeddings as $embedding)
		{
			$storedEmbeddings[(int)$embedding->getId()] = $embedding;
		}
		$stored = array_map(static fn(Embedding $embedding): ?string => $embedding->getPlacement(), $storedEmbeddings);
		$keptIds = [];
		$addedCodes = [];

		foreach ($placements as $placement)
		{
			$storedId = array_search($placement, $stored, true);
			if ($storedId !== false)
			{
				$keptIds[] = $storedId;
				unset($stored[$storedId]);
			}
			else
			{
				$addedCodes[] = $placement;
			}
		}

		$createdIds = [];
		try
		{
			foreach (array_keys($stored) as $embeddingId)
			{
				$this->embeddingRepository->deleteById($embeddingId);
			}

			foreach ($keptIds as $embeddingId)
			{
				$embedding = $storedEmbeddings[$embeddingId]
					->setHandler($handler)
					->setLanguages($languages)
				;
				$this->embeddingRepository->save($embedding);
			}

			foreach ($addedCodes as $code)
			{
				$embedding = new Embedding(
					placement: $code,
					handler: $handler,
					languages: $languages,
					moduleId: EmbeddingOwnerResolver::MODULE_ID_REST,
					entityType: EmbeddingOwnerResolver::ENTITY_TYPE_APP,
					entityId: (string)$appId,
				);
				$this->embeddingRepository->save($embedding);
				$createdIds[(int)$embedding->getId()] = $code;
			}
		}
		catch (PersistenceException $exception)
		{
			$previous = $exception->getPrevious();
			if ($previous !== null)
			{
				throw $previous;
			}

			throw new IntegrationComponentException([new Error($exception->getMessage())]);
		}

		return $createdIds;
	}

	private function resolveTitles(array $names, string $appName): array
	{
		$titles = [];
		foreach ($names as $languageId => $title)
		{
			if (trim((string)$title) !== '')
			{
				$titles[$languageId] = (string)$title;
			}
		}

		$languages = Lang::listLanguage();
		foreach ($languages as $languageId)
		{
			if (isset($titles[$languageId]))
			{
				return $titles;
			}
		}

		$titles[$languages[0]] = $appName;

		return $titles;
	}
}
