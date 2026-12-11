<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item;

use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class DeleteCheckListItemHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(DeleteCheckListItemCommand $command): void
	{
		$this->checkListTemplateService->deleteItem(
			id: $command->id,
			templateId: $command->templateId,
			userId: $command->userId,
		);
	}
}
