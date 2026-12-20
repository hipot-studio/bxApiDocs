<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Section;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Progress;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;
use Bitrix\Main\Entity\EntityInterface;

class Subsection implements EntityInterface
{
	/** @param list<Step> $steps */
	public function __construct(
		private readonly string $code,
		private readonly array $steps,
		private readonly bool $disabled,
	)
	{
	}

	public function getId(): string
	{
		return $this->code;
	}

	public function getCode(): string
	{
		return $this->code;
	}

	/** @return list<Step> */
	public function getSteps(): array
	{
		return $this->steps;
	}

	public function isDisabled(): bool
	{
		return $this->disabled;
	}

	public function getProgress(): Progress
	{
		if ($this->disabled)
		{
			return new Progress(0, 0);
		}

		$available = array_filter($this->steps, static fn(Step $step) => !$step->isDisabled());
		$completed = array_filter($available, static fn(Step $step) => $step->isCompleted());

		return new Progress(count($completed), count($available));
	}
}
