<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity;

use Bitrix\Tasks\Scrum\Form\EntityForm;

enum ScrumPlacement: string
{
	case Backlog = 'backlog';
	case ActiveSprint = 'activeSprint';
	case PlannedSprint = 'plannedSprint';
	case CompletedSprint = 'completedSprint';
	case None = 'none';

	/**
	 * The placement of a task is the scrum entity of its item, never its stage: a task keeps its
	 * stage after the sprint is completed, when the stage no longer tells where the task lives.
	 */
	public static function fromEntity(EntityForm $entity): self
	{
		if ($entity->isEmpty())
		{
			return self::None;
		}

		if ($entity->getEntityType() === EntityForm::BACKLOG_TYPE)
		{
			return self::Backlog;
		}

		if ($entity->getEntityType() !== EntityForm::SPRINT_TYPE)
		{
			return self::None;
		}

		return match (true)
		{
			$entity->isActiveSprint() => self::ActiveSprint,
			$entity->isPlannedSprint() => self::PlannedSprint,
			$entity->isCompletedSprint() => self::CompletedSprint,
			default => self::None,
		};
	}

	public function isSprint(): bool
	{
		return match ($this)
		{
			self::ActiveSprint, self::PlannedSprint, self::CompletedSprint => true,
			self::Backlog, self::None => false,
		};
	}
}
