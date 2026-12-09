<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\Reaction;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Vibecodeconnector\Internal\Exception\CatalogItemNotFoundException;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\AccessCodes;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\CatalogItemRepository;
use Bitrix\Vibecodeconnector\Internal\Repository\Catalog\ReactionRepository;

final class SetCatalogItemReactionCommandHandler
{
	public function __construct(
		private readonly CatalogItemRepository $itemRepository = new CatalogItemRepository(),
		private readonly ReactionRepository $reactionRepository = new ReactionRepository(),
		private readonly AccessCodes $accessCodes = new AccessCodes(),
	) {}

	public function __invoke(SetCatalogItemReactionCommand $command): array
	{
		$this->assertAccessible($command);
		$this->reactionRepository->setSelected($command->catalogItemId, $command->userId, $command->selected);
		$states = $this->reactionRepository->getStates([$command->catalogItemId], $command->userId);

		return $states[$command->catalogItemId];
	}

	private function assertAccessible(SetCatalogItemReactionCommand $command): void
	{
		if ($command->userId > 0 && $this->itemRepository->isAccessibleToUser(
			$command->catalogItemId,
			$command->userId,
			$this->accessCodes->getUserCodes($command->userId),
		))
		{
			return;
		}

		if ($this->itemRepository->getById($command->catalogItemId) === null)
		{
			throw new CatalogItemNotFoundException($command->catalogItemId);
		}

		throw new AccessDeniedException('User has no access to this catalog item');
	}

}
