<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service;

use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Delete\Config\DeleteConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\DeleteService;
use Bitrix\Tasks\V2\Internal\Service\Template\TemplateRelationLock;

class DeleteTemplateService
{
	public function __construct(
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly DeleteService $deleteService,
		private readonly TemplateRelationLock $templateRelationLock,
	)
	{

	}

	public function delete(int $templateId, DeleteConfig $config, bool $useConsistency = true): bool
	{
		if ($useConsistency)
		{
			return $this->templateRelationLock->wrap(
				templateIds: [$templateId],
				taskIds: [],
				operation: fn () => $this->consistencyResolver->resolve('template.delete')->wrap(
					fn () => $this->deleteService->delete($templateId, $config),
				),
			);
		}

		return $this->deleteService->delete($templateId, $config);
	}
}
