<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\ConfigureMenuStep;
use Bitrix\Intranet\Internal\Service\ImplementationSection\StepCompletionService;
use Bitrix\Main\Result;

class CompleteMenuConfigurationHandler
{
	private readonly StepCompletionService $stepCompletionService;

	public function __construct(?StepCompletionService $stepCompletionService = null)
	{
		$this->stepCompletionService = $stepCompletionService ?? new StepCompletionService();
	}

	public function __invoke(CompleteMenuConfigurationCommand $command): Result
	{
		$this->stepCompletionService->complete(new ConfigureMenuStep(), $command->userId);

		return new Result();
	}
}
