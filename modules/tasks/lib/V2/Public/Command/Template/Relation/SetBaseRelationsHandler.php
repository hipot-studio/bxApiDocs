<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\Relation;

use Bitrix\Main\ArgumentException;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\PostCommitActionCollection;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateParentService;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;
use Throwable;

class SetBaseRelationsHandler
{
	public function __construct(
		private readonly TemplateParentService $templateParentService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateRelationLock $templateRelationLock,
		private readonly TemplateRepositoryInterface $templateRepository,
	)
	{
	}

	public function __invoke(SetBaseRelationsCommand $command): void
	{
		$templateIds = array_values(array_unique($command->templateIds));
		sort($templateIds, SORT_NUMERIC);
		$postCommitActions = new PostCommitActionCollection();

		$this->templateRelationLock->wrap(
			templateIds: [...$templateIds, $command->baseTemplateId],
			taskIds: [],
			operation: function () use ($command, $templateIds, $postCommitActions): void {
				try
				{
					$this->consistencyResolver->resolve('template.update')->wrap(function () use (
						$command,
						$templateIds,
						$postCommitActions,
					): void {
						if ($command->noOverride)
					{
							$parentIds = $this->templateParentService->getParentIds($templateIds);
							foreach ($templateIds as $templateId)
							{
								if ((int)($parentIds[$templateId] ?? 0) > 0)
								{
									throw new ArgumentException('Template already has a parent.');
								}
							}
						}

						if (
							in_array($command->baseTemplateId, $templateIds, true)
							|| $this->templateParentService->wouldCreateCycle($templateIds, $command->baseTemplateId)
						)
						{
							throw new ArgumentException('Template relation would create a cycle.');
						}

						foreach ($templateIds as $templateId)
						{
							$this->templateParentService->setParent(
								templateId: $templateId,
								baseTemplateId: $command->baseTemplateId,
								userId: $command->userId,
								useConsistency: false,
								postCommitActions: $postCommitActions,
							);
						}
					});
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
