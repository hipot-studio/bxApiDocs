<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Pull\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Progress;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;
use Bitrix\Main\Loader;

class StepUpdateNotifier
{
	public function sendStepUpdate(
		Section $section,
		Step $step,
		Progress $sectionProgress,
		Progress $overallProgress,
	): void
	{
		$this->sendPull([
			'moduleId' => $section->getModuleId(),
			'sectionCode' => $section->getCode(),
			'update' => [
				'stepCode' => $step->getCode(),
				'status' => $step->getStatus()->value,
				'sectionProgress' => $sectionProgress->toArray(),
				'overallProgress' => $overallProgress->getPercent(),
			],
		]);
	}

	protected function sendPull(array $payload): void
	{
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		\CPullStack::AddShared([
			'module_id' => 'intranet',
			'command' => 'onImplementationSectionStepUpdated',
			'params' => $payload,
		]);
	}
}
