<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service;

use Bitrix\Tasks\Control\Exception\TemplateUpdateException;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\UpdateUserFields;
use Bitrix\Tasks\V2\Internal\Service\Template\UpdateService;

class UpdateTemplateService
{
	public function __construct(
		private readonly UpdateService $updateService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateRepositoryInterface $templateRepository,
		private readonly TemplateRelationLock $templateRelationLock,
	)
	{

	}

	public function update(Template $template, UpdateConfig $config, bool $useConsistency = true): Template
	{
		$operation = function () use ($template, $config): Template {
			[$updatedTemplate, $fields] = $this->updateService->update($template, $config);

			if (!(new UpdateUserFields($config))($fields))
			{
				throw new TemplateUpdateException('Failed to update template user fields');
			}

			return $updatedTemplate;
		};

		if ($useConsistency)
		{
			$consistentOperation = fn (): Template => $this->consistencyResolver
				->resolve('template.update')
				->wrap($operation)
			;

			$updatedTemplate = $this->changesRelations($template)
				? $this->templateRelationLock->wrap(
					templateIds: $this->getTemplateRelationIds($template),
					taskIds: $template->dependsOn ?? [],
					operation: $consistentOperation,
				)
				: $consistentOperation();
		}
		else
		{
			$updatedTemplate = $operation();
		}

		return $this->templateRepository->getById($updatedTemplate->getId());
	}

	private function changesRelations(Template $template): bool
	{
		return
			$template->base !== null
			|| $template->baseTemplateId !== null
			|| $template->dependsOn !== null;
	}

	private function getTemplateRelationIds(Template $template): array
	{
		return array_filter([
			$template->id,
			$template->base?->id,
			$template->baseTemplateId,
		], static fn (mixed $id): bool => (int)$id > 0);
	}
}
