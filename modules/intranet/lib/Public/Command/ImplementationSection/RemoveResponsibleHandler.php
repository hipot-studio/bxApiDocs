<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Intranet\Internal\Service\ImplementationSection\ResponsibleService;
use Bitrix\Main\Result;

class RemoveResponsibleHandler
{
	private readonly ResponsibleService $responsibleService;

	public function __construct(?ResponsibleService $responsibleService = null)
	{
		$this->responsibleService = $responsibleService ?? new ResponsibleService();
	}

	public function __invoke(RemoveResponsibleCommand $command): Result
	{
		return $this->responsibleService->remove(
			$command->moduleId,
			$command->sectionCode,
			$command->userId,
		);
	}
}
