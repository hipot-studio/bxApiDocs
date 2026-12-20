<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

use Bitrix\Main\Entity\EntityInterface;

abstract class Step implements EntityInterface
{
	private StepStatus $status = StepStatus::NotStarted;

	public function getCode(): string
	{
		return static::CODE;
	}

	public function getAction(): ?Action
	{
		return null;
	}

	public function isDisabled(): bool
	{
		return false;
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		return false;
	}

	public function getId(): string
	{
		return $this->getCode();
	}

	public function getStatus(): StepStatus
	{
		return $this->status;
	}

	public function setStatus(StepStatus $status): void
	{
		$this->status = $status;
	}

	public function isCompleted(): bool
	{
		return $this->status === StepStatus::Done;
	}
}
