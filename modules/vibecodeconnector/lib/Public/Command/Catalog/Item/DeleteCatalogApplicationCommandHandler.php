<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item;

use Bitrix\Main;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemType;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete\CatalogApplicationDeleteClassifier;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete\CatalogApplicationDeleteClientFactory;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete\CatalogApplicationDeleteDecision;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete\CatalogApplicationDeleteGroup;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete\CatalogItemLocalRemover;
use Psr\Log\LoggerInterface;

final class DeleteCatalogApplicationCommandHandler
{
	public const ERROR_ITEM_NOT_FOUND = 'CATALOG_ITEM_NOT_FOUND';
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_ITEM_INACTIVE = 'CATALOG_ITEM_INACTIVE';
	public const ERROR_ITEM_NOT_APPLICATION = 'CATALOG_ITEM_NOT_APPLICATION';

	private const LOGGER_ID = 'vibecodeconnector.catalog.application_delete';

	public function __construct(
		private readonly CatalogApplicationDeleteClientFactory $clientFactory = new CatalogApplicationDeleteClientFactory(),
		private readonly CatalogApplicationDeleteClassifier $classifier = new CatalogApplicationDeleteClassifier(),
		private readonly CatalogItemLocalRemover $localRemover = new CatalogItemLocalRemover(),
		private readonly CatalogItemRepository $repository = new CatalogItemRepository(),
		private ?LoggerInterface $logger = null,
	)
	{
	}

	public function __invoke(DeleteCatalogApplicationCommand $command): Main\Result
	{
		$item = $this->repository->getById($command->catalogItemId);
		$refusal = $this->findRefusal($item, $command);
		if ($refusal !== null)
		{
			return $refusal;
		}

		$reply = $this->clientFactory
			->forItem($item)
			->delete($command->catalogItemId, $command->userId)
		;
		$decision = $this->classifier->classify($reply, $command->catalogItemId);

		return $this->applyDecision($item, $decision);
	}

	private function findRefusal(?CatalogItem $item, DeleteCatalogApplicationCommand $command): ?Main\Result
	{
		if ($item === null)
		{
			return $this->refuse('Catalog item was not found.', self::ERROR_ITEM_NOT_FOUND);
		}

		if (!$command->isAdmin && $item->getOwnerId() !== $command->userId)
		{
			return $this->refuse('User cannot delete this catalog item.', self::ERROR_ACCESS_DENIED);
		}

		if ($item->isDeactivated())
		{
			return $this->refuse('Catalog item is inactive.', self::ERROR_ITEM_INACTIVE);
		}

		if ($item->getType() !== CatalogItemType::Application)
		{
			return $this->refuse('Catalog item is not an application.', self::ERROR_ITEM_NOT_APPLICATION);
		}

		return null;
	}

	private function applyDecision(CatalogItem $item, CatalogApplicationDeleteDecision $decision): Main\Result
	{
		$group = $decision->group;
		$cardRemoved = false;

		if ($decision->removeCard)
		{
			try
			{
				$this->localRemover->remove($item);
				$cardRemoved = true;
			}
			catch (\Throwable $exception)
			{
				$group = CatalogApplicationDeleteGroup::Partial;
				$this->getLogger()->error('Catalog item was not removed locally after Vibecode deletion', [
					'catalogItemId' => (int)$item->getId(),
					'group' => $decision->group->value,
					'exception' => $exception->getMessage(),
				]);
			}
		}

		$this->getLogger()->info('Catalog application deletion finished', [
			'catalogItemId' => (int)$item->getId(),
			'group' => $group->value,
			'vibecodeCode' => $decision->vibecodeCode,
			'cardRemoved' => $cardRemoved,
		]);

		$data = [
			'result' => $group->value,
			'cardRemoved' => $cardRemoved,
		];
		if ($group === CatalogApplicationDeleteGroup::Partial && $decision->keysRevoked !== null)
		{
			$data['keysRevoked'] = $decision->keysRevoked;
		}

		return (new Main\Result())->setData($data);
	}

	private function refuse(string $message, string $code): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error($message, $code));
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID);
	}
}
