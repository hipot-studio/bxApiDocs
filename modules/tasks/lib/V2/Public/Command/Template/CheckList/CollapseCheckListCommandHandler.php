<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service;

class CollapseCheckListCommandHandler
{
	public function __construct(
		private readonly Service\CheckList\UserOptionService $userOptionService,
		private readonly CheckListEntityRepositoryInterface $checkListEntityRepository,
	)
	{
	}

	public function __invoke(CollapseCheckListCommand $command): void
	{
		if ($command->templateId !== null)
		{
			$entityId = $this->checkListEntityRepository->getIdByCheckListId(
				$command->checkListId,
				Entity\CheckList\Type::Template,
			);

			if ($entityId !== $command->templateId)
			{
				throw new CheckListItemForeignEntityException($command->checkListId, $command->templateId);
			}
		}

		$this->userOptionService->delete(new Entity\CheckList\UserOption(
			userId: $command->userId,
			itemId: $command->checkListId,
			code: Entity\CheckList\Option::EXPANDED,
		));

		$this->userOptionService->add(new Entity\CheckList\UserOption(
			userId: $command->userId,
			itemId: $command->checkListId,
			code: Entity\CheckList\Option::COLLAPSED,
		));
	}
}
