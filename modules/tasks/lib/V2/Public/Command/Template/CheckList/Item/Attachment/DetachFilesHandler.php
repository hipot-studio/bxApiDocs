<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment;

use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class DetachFilesHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(DetachFilesCommand $command): void
	{
		$this->checkListTemplateService->detachFiles(
			id: $command->checkListItemId,
			templateId: $command->templateId,
			attachmentIds: $command->attachmentIds,
			userId: $command->userId,
		);
	}
}
