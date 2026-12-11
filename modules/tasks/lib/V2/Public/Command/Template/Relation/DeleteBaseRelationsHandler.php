<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\Relation;

use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\PostCommitActionCollection;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateParentService;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;
use Throwable;

class DeleteBaseRelationsHandler
{
	public function __construct(
		private readonly TemplateParentService $templateParentService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateRelationLock $templateRelationLock,
		private readonly TemplateRepositoryInterface $templateRepository,
	)
	{
	}

	public function __invoke(DeleteBaseRelationsCommand $command): void
	{
		$templateIds = array_values(array_unique($command->templateIds));
		sort($templateIds, SORT_NUMERIC);
		$postCommitActions = new PostCommitActionCollection();

		$this->templateRelationLock->wrap(
			templateIds: $templateIds,
			taskIds: [],
			operation: function () use ($command, $templateIds, $postCommitActions): void {
				try
				{
					$this->consistencyResolver->resolve('template.update')->wrap(
						function () use ($command, $templateIds, $postCommitActions): void {
							foreach ($templateIds as $templateId)
							{
								$this->templateParentService->deleteParent(
									templateId: $templateId,
									userId: $command->userId,
									useConsistency: false,
									postCommitActions: $postCommitActions,
								);
							}
						},
					);
				}
				catch (Throwable $throwable)
				{
					$this->invalidateTemplates($templateIds);

					throw $throwable;
				}

				$postCommitActions->execute();
			},
		);
	}

	private function invalidateTemplates(array $templateIds): void
	{
		foreach ($templateIds as $templateId)
		{
			try
			{
				$this->templateRepository->invalidate($templateId);
			}
			catch (Throwable $throwable)
			{
				LogFacade::logThrowable($throwable);
			}
		}
	}
}
