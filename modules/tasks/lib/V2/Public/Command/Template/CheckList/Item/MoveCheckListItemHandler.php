<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item;

use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class MoveCheckListItemHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(MoveCheckListItemCommand $command): void
	{
		$this->checkListTemplateService->moveItem(
			id: $command->id,
			templateId: $command->templateId,
			parentId: $command->parentId,
			sortIndex: $command->sortIndex,
			userId: $command->userId,
		);
	}
}
