<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\Attachment;

use Bitrix\Tasks\V2\Internal\Integration\Disk\Service\Template\AttachmentService;

class AttachFilesHandler
{
	public function __construct(
		private readonly AttachmentService $attachmentService,
	)
	{
	}

	public function __invoke(AttachFilesCommand $command): void
	{
		$this->attachmentService->add(
			templateId: $command->templateId,
			userId: $command->userId,
			fileIds: $command->fileIds,
		);
	}
}
