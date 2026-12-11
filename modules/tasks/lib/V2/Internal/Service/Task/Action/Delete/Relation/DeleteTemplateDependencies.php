<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Delete\Relation;

use Bitrix\Tasks\Control\TemplateDependence;

class DeleteTemplateDependencies
{
	public function __construct(
		private readonly bool $useConsistency = false,
	)
	{
	}

	public function __invoke(array $fullTaskData): void
	{
		TemplateDependence::deleteByDependencyId(
			(int)$fullTaskData['ID'],
			$this->useConsistency,
		);
	}
}
