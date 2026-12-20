<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\StepStatus;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\StepUpdate;

class AutomaticStepCompletion
{
	/** @return list<StepUpdate> */
	public function completeMatchingSteps(Section $section): array
	{
		$updates = [];

		foreach ($section->getSubsections() as $subsection)
		{
			foreach ($subsection->getSteps() as $step)
			{
				if ($step->isCompleted() || $step->isDisabled() || !$step->isAlreadyDone($section->getResponsibleId()))
				{
					continue;
				}

				$step->setStatus(StepStatus::Done);
				$updates[] = new StepUpdate($step, $section->getProgress());
			}
		}

		return $updates;
	}
}
