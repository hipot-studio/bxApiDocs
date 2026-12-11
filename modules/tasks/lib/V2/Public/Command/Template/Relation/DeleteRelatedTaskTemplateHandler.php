<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\Relation;

use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Template\RelatedTaskTemplateService;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;

class DeleteRelatedTaskTemplateHandler
{
	public function __construct(
		private readonly RelatedTaskTemplateService $relatedTaskTemplateService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateRelationLock $templateRelationLock,
	)
	{
	}

	public function __invoke(DeleteRelatedTaskTemplateCommand $command): Template
	{
		return $this->templateRelationLock->wrap(
			templateIds: [$command->templateId],
			taskIds: [$command->relatedTaskId],
			operation: function () use ($command): Template {
				if ($command->useConsistency)
				{
					return $this->consistencyResolver->resolve('template.related.add')->wrap(
						fn (): Template => $this->relatedTaskTemplateService->delete(
							$command->templateId,
							[$command->relatedTaskId],
							false,
						),
					);
				}

				return $this->relatedTaskTemplateService->delete(
					$command->templateId,
					[$command->relatedTaskId],
					false,
				);
			},
		);
	}
}
