<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\Relation;

use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Template\RelatedTaskTemplateService;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;

class AddRelatedTaskTemplatesHandler
{
	public function __construct(
		private readonly RelatedTaskTemplateService $relatedTaskTemplateService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateRelationLock $templateRelationLock,
	)
	{
	}

	public function __invoke(AddRelatedTaskTemplatesCommand $command): void
	{
		$this->templateRelationLock->wrap(
			templateIds: [$command->templateId],
			taskIds: $command->relatedTaskIds,
			operation: fn () => $this->consistencyResolver->resolve('template.related.add')->wrap(
				function () use ($command): void {
					$this->relatedTaskTemplateService->add(
						$command->templateId,
						array_values(array_unique($command->relatedTaskIds)),
						false,
					);
				},
			),
		);
	}
}
