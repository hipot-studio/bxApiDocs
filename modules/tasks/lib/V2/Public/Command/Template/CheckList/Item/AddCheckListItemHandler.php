<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class AddCheckListItemHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(AddCheckListItemCommand $command): Entity\CheckList\CheckListItem
	{
		return $this->checkListTemplateService->addItem(
			item: $command->item,
			templateId: $command->templateId,
			userId: $command->userId,
		);
	}
}
