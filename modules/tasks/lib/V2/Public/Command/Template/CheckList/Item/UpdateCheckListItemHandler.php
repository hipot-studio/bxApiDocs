<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item;

use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class UpdateCheckListItemHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(UpdateCheckListItemCommand $command): void
	{
		$this->checkListTemplateService->updateItem(
			item: $command->item,
			templateId: $command->templateId,
			userId: $command->userId,
		);
	}
}
