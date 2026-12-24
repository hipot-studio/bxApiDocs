<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\Application\AppFilter;
use Bitrix\Rest\Internal\Repository\Application\AppRepository;
use Bitrix\Rest\Internal\Repository\EmbeddingRepository;

class ApplicationRemover
{
	public function __construct(
		private readonly AppRepository $appRepository = new AppRepository(),
		private readonly EmbeddingRepository $embeddingRepository = new EmbeddingRepository(),
	)
	{
	}

	public function remove(int $appId): void
	{
		if ($appId <= 0 || !$this->appRepository->exists((new AppFilter())->ids([$appId])))
		{
			return;
		}

		try
		{
			foreach (array_keys($this->embeddingRepository->getPlacementsByAppId($appId)) as $embeddingId)
			{
				$this->embeddingRepository->deleteById($embeddingId);
			}

			$this->appRepository->delete($appId);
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
	}
}
