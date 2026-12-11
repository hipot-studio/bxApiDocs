<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service;

use Bitrix\Tasks\Control\Exception\TemplateAddException;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Add\AddUserFields;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\AddService;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;

class AddTemplateService
{
	public function __construct(
		private readonly AddService $addService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateRelationLock $templateRelationLock,
	)
	{

	}
	
	public function add(Template $template, AddConfig $config, bool $useConsistency = true): Template
	{
		$operation = function () use ($template, $config): Template {
			[$createdTemplate, $fields] = $this->addService->add($template, $config);

			if (!(new AddUserFields($config))($fields))
			{
				throw new TemplateAddException('Failed to update template user fields');
			}

			return $createdTemplate;
		};

		if (!$useConsistency)
		{
			return $operation();
		}

		$consistentOperation = fn (): Template => $this->consistencyResolver
			->resolve('template.add')
			->wrap($operation)
		;

		if (!$this->hasRelations($template))
		{
			return $consistentOperation();
		}

		return $this->templateRelationLock->wrap(
			templateIds: $this->getTemplateRelationIds($template),
			taskIds: $template->dependsOn ?? [],
			operation: $consistentOperation,
		);
	}

	private function hasRelations(Template $template): bool
	{
		return
			$this->getTemplateRelationIds($template) !== []
			|| array_filter($template->dependsOn ?? [], static fn (mixed $id): bool => (int)$id > 0) !== [];
	}

	private function getTemplateRelationIds(Template $template): array
	{
		return array_filter([
			$template->base?->id,
			$template->baseTemplateId,
		], static fn (mixed $id): bool => (int)$id > 0);
	}
}
