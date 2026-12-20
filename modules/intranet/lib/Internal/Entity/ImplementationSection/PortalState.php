<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Main\Entity\EntityCollection;

class PortalState
{
	public function __construct(
		private readonly Header $header,
		private readonly EntityCollection $sections,
	)
	{
	}

	public function getHeader(): Header
	{
		return $this->header;
	}

	public function getSections(): EntityCollection
	{
		return $this->sections;
	}

	public function findSection(string $moduleId, string $code): ?Section
	{
		foreach ($this->sections as $section)
		{
			if ($section->getModuleId() === $moduleId && $section->getCode() === $code)
			{
				return $section;
			}
		}

		return null;
	}

	public function findSectionByStep(string $stepCode): ?Section
	{
		foreach ($this->sections as $section)
		{
			if ($section->findStepByCode($stepCode) !== null)
			{
				return $section;
			}
		}

		return null;
	}

	public function getProgress(): Progress
	{
		return Progress::sum(array_map(static fn(Section $section) => $section->getProgress(), [...$this->sections]));
	}
}
