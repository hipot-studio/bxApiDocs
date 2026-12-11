<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Service\Template;

use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\PostCommitActionCollection;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateMutationService;
use Bitrix\Tasks\V2\Internal\Service\UpdateTemplateService;

class AttachmentService
{
	public function __construct(
		private readonly UpdateTemplateService $updateService,
		private readonly TemplateReadRepositoryInterface $templateReadRepository,
		private readonly TemplateMutationService $templateMutationService,
	)
	{
	}

	public function add(int $templateId, int $userId, array $fileIds): ?Template
	{
		if ($fileIds === [])
		{
			return null;
		}

		return $this->templateMutationService->execute(
			$templateId,
			function (PostCommitActionCollection $postCommitActions) use ($templateId, $userId, $fileIds): Template
			{
				$current = $this->templateReadRepository->getAttachmentIds($templateId);
				$next = array_values(array_unique(array_merge($current, $fileIds)));

				return $this->updateService->update(
					template: new Template(id: $templateId, fileIds: $next),
					config: new UpdateConfig(userId: $userId, postCommitActions: $postCommitActions),
					useConsistency: false,
				);
			},
		);
	}

	public function delete(int $templateId, int $userId, array $fileIds): ?Template
	{
		if ($fileIds === [])
		{
			return null;
		}

		return $this->templateMutationService->execute(
			$templateId,
			function (PostCommitActionCollection $postCommitActions) use ($templateId, $userId, $fileIds): Template
			{
				$current = $this->templateReadRepository->getAttachmentIds($templateId);
				$next = array_values(array_diff($current, $fileIds));
				if ($next === [])
				{
					$next = [''];
				}

				return $this->updateService->update(
					template: new Template(id: $templateId, fileIds: $next),
					config: new UpdateConfig(userId: $userId, postCommitActions: $postCommitActions),
					useConsistency: false,
				);
			},
		);
	}
}
