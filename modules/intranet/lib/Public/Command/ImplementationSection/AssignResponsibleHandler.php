<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Intranet\Internal\Service\ImplementationSection\ResponsibleService;
use Bitrix\Main\Result;

class AssignResponsibleHandler
{
	private readonly ResponsibleService $responsibleService;

	public function __construct(?ResponsibleService $responsibleService = null)
	{
		$this->responsibleService = $responsibleService ?? new ResponsibleService();
	}

	public function __invoke(AssignResponsibleCommand $command): Result
	{
		return $this->responsibleService->assign(
			$command->moduleId,
			$command->sectionCode,
			$command->responsibleId,
			$command->userId,
		);
	}
}
