<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\NewApps;

use Bitrix\Main\UserTable;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItemType;
use Bitrix\Vibecodeconnector\Internal\Model\Catalog\CatalogItemTable;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\CatalogAvailabilityMessage;

final class AvailabilityScheduler
{
	public function __construct(
		private readonly CatalogItemRepository $items = new CatalogItemRepository(),
	)
	{}

	public function scheduleItem(int $itemId): void
	{
		$item = $this->items->getById($itemId);
		if ($item === null || $item->getType() !== CatalogItemType::Application)
		{
			return;
		}

		$lastUser = UserTable::query()
			->setSelect(['ID'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;
		$this->send(new CatalogAvailabilityMessage(
			catalogItemId: $itemId,
			maxId: (int)($lastUser['ID'] ?? 0),
		));
	}

	public function scheduleUser(int $userId): void
	{
		if ($userId <= 0)
		{
			return;
		}

		$lastItem = CatalogItemTable::query()
			->setSelect(['ID'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;
		$this->send(new CatalogAvailabilityMessage(
			userId: $userId,
			maxId: (int)($lastItem['ID'] ?? 0),
		));
	}

	private function send(CatalogAvailabilityMessage $message): void
	{
		$message->send(CatalogAvailabilityMessage::QUEUE);
	}
}
