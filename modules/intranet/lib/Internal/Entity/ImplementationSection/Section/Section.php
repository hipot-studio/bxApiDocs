<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Section;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Progress;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\StepStatus;
use Bitrix\Main\Entity\EntityInterface;

class Section implements EntityInterface
{
	/** @param list<Subsection> $subsections */
	public function __construct(
		private readonly string $moduleId,
		private readonly string $code,
		private array $subsections = [],
		private ?int $responsibleId = null,
	)
	{
	}

	public function getId(): string
	{
		return $this->moduleId . ':' . $this->code;
	}

	public function getModuleId(): string
	{
		return $this->moduleId;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	/** @return list<Subsection> */
	public function getSubsections(): array
	{
		return $this->subsections;
	}

	/** @param list<Subsection> $subsections */
	public function setSubsections(array $subsections): void
	{
		$this->subsections = $subsections;
	}

	public function getResponsibleId(): ?int
	{
		return $this->responsibleId;
	}

	public function setResponsibleId(?int $responsibleId): void
	{
		$this->responsibleId = $responsibleId;
	}

	public function setStepStatus(string $stepCode, StepStatus $status): ?Step
	{
		$step = $this->findStepByCode($stepCode);
		$step?->setStatus($status);

		return $step;
	}

	public function findStepByCode(string $stepCode): ?Step
	{
		foreach ($this->subsections as $subsection)
		{
			foreach ($subsection->getSteps() as $step)
			{
				if ($step->getCode() === $stepCode)
				{
					return $step;
				}
			}
		}

		return null;
	}

	public function getProgress(): Progress
	{
		return Progress::sum(array_map(static fn(Subsection $subsection) => $subsection->getProgress(), $this->subsections));
	}
}
