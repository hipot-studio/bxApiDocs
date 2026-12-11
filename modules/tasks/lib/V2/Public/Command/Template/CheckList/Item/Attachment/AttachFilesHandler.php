<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment;

use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class AttachFilesHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(AttachFilesCommand $command): void
	{
		$this->checkListTemplateService->attachFiles(
			id: $command->checkListItemId,
			templateId: $command->templateId,
			fileIds: $command->fileIds,
			userId: $command->userId,
		);
	}
}
