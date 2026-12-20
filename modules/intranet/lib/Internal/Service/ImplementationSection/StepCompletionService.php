<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\StepStatus;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\StepNotFoundException;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\UserIsNotResponsibleException;
use Bitrix\Intranet\Internal\Integration\Pull\ImplementationSection\StepUpdateNotifier;
use Bitrix\Intranet\Internal\Repository\ImplementationSection\PortalStateRepository;

class StepCompletionService
{
	private readonly PortalStateRepository $storage;
	private readonly StepUpdateNotifier $stepUpdateNotifier;

	public function __construct(?PortalStateRepository $storage = null, ?StepUpdateNotifier $stepUpdateNotifier = null)
	{
		$this->storage = $storage ?? new PortalStateRepository();
		$this->stepUpdateNotifier = $stepUpdateNotifier ?? new StepUpdateNotifier();
	}

	public function complete(Step $step, ?int $userId = null): void
	{
		$code = $step->getCode();
		$state = $this->storage->load();
		$section = $state->findSectionByStep($code) ?? throw new StepNotFoundException();

		if ($userId !== null && $section->getResponsibleId() !== $userId)
		{
			throw new UserIsNotResponsibleException();
		}

		$stored = $section->findStepByCode($code);

		if ($stored->isCompleted() || $stored->isDisabled())
		{
			return;
		}

		$stored->setStatus(StepStatus::Done);
		$this->storage->save($state);
		$this->stepUpdateNotifier->sendStepUpdate($section, $stored, $section->getProgress(), $state->getProgress());
	}
}
