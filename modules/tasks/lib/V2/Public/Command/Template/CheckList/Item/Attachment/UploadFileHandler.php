<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment;

use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTemplateService;

class UploadFileHandler
{
	public function __construct(
		private readonly CheckListTemplateService $checkListTemplateService,
	)
	{
	}

	public function __invoke(UploadFileCommand $command): int
	{
		return $this->checkListTemplateService->uploadAttachment(
			id: $command->checkListItemId,
			templateId: $command->templateId,
			name: $command->name,
			content: $command->content,
			userId: $command->userId,
		);
	}
}
