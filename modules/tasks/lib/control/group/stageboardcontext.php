<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Tasks\Kanban\StagesTable;

/**
 * Board a mass stage move happens on. The stage work mode is derived from the mode here, so both
 * the kanban component and the group action controller address the same board the same way.
 */
final class StageBoardContext
{
	public const MODE_GROUP = 'group';
	public const MODE_PERSONAL = 'personal';
	public const MODE_TIMELINE = 'timeline';
	public const MODE_SPRINT = 'sprint';

	public const MODES = [
		self::MODE_GROUP,
		self::MODE_PERSONAL,
		self::MODE_TIMELINE,
		self::MODE_SPRINT,
	];

	public function __construct(
		public readonly int $stagesEntityId,
		public readonly string $boardMode,
		public readonly int $groupId = 0,
		public readonly int $ownerId = 0,
		public readonly int $sprintId = 0,
	)
	{
	}

	public static function forGroup(int $groupId): self
	{
		return new self($groupId, self::MODE_GROUP, groupId: $groupId);
	}

	public static function forPersonal(int $ownerId, int $groupId = 0): self
	{
		return new self($ownerId, self::MODE_PERSONAL, groupId: $groupId, ownerId: $ownerId);
	}

	public static function forTimeline(int $ownerId, int $groupId = 0): self
	{
		return new self($ownerId, self::MODE_TIMELINE, groupId: $groupId, ownerId: $ownerId);
	}

	public static function forActiveSprint(int $sprintId, int $groupId): self
	{
		return new self($sprintId, self::MODE_SPRINT, groupId: $groupId, sprintId: $sprintId);
	}

	/**
	 * The component has already resolved its stage entity in init(), so the context takes it as is
	 * instead of deriving it a second time.
	 */
	public static function fromComponentParams(array $params): self
	{
		$groupId = (int)($params['GROUP_ID'] ?? 0);
		$ownerId = (int)($params['USER_ID'] ?? 0);
		$sprintId = (int)($params['SPRINT_ID'] ?? -1);

		if (($params['TIMELINE_MODE'] ?? 'N') === 'Y')
		{
			return new self(
				(int)($params['STAGES_ENTITY_ID'] ?? $ownerId),
				self::MODE_TIMELINE,
				groupId: $groupId,
				ownerId: $ownerId,
			);
		}

		if (($params['PERSONAL'] ?? 'N') === 'Y')
		{
			return new self(
				(int)($params['STAGES_ENTITY_ID'] ?? $ownerId),
				self::MODE_PERSONAL,
				groupId: $groupId,
				ownerId: $ownerId,
			);
		}

		if ($sprintId >= 0)
		{
			return new self(
				(int)($params['STAGES_ENTITY_ID'] ?? $sprintId),
				self::MODE_SPRINT,
				groupId: $groupId,
				sprintId: $sprintId,
			);
		}

		return new self(
			(int)($params['STAGES_ENTITY_ID'] ?? $groupId),
			self::MODE_GROUP,
			groupId: $groupId,
		);
	}

	public static function isKnownMode(string $boardMode): bool
	{
		return in_array($boardMode, self::MODES, true);
	}

	public function getStagesWorkMode(): string
	{
		return match ($this->boardMode)
		{
			self::MODE_TIMELINE => StagesTable::WORK_MODE_TIMELINE,
			self::MODE_PERSONAL => StagesTable::WORK_MODE_USER,
			self::MODE_SPRINT => StagesTable::WORK_MODE_ACTIVE_SPRINT,
			default => StagesTable::WORK_MODE_GROUP,
		};
	}

	/**
	 * Boards keeping the card position in stage relations instead of TASK.STAGE_ID only. A timeline
	 * computes its column from dates and keeps no relations.
	 */
	public function getStageRelationWorkMode(): ?string
	{
		return match ($this->boardMode)
		{
			self::MODE_PERSONAL => StagesTable::WORK_MODE_USER,
			self::MODE_SPRINT => $this->sprintId > 0 ? StagesTable::WORK_MODE_ACTIVE_SPRINT : null,
			default => null,
		};
	}

	public function usesStageRelations(): bool
	{
		return $this->getStageRelationWorkMode() !== null;
	}

	public function isPersonal(): bool
	{
		return $this->boardMode === self::MODE_PERSONAL;
	}

	public function isTimeline(): bool
	{
		return $this->boardMode === self::MODE_TIMELINE;
	}

	public function isActiveSprint(): bool
	{
		return $this->getStageRelationWorkMode() === StagesTable::WORK_MODE_ACTIVE_SPRINT;
	}

	public function isGroupBoard(): bool
	{
		return $this->boardMode === self::MODE_GROUP;
	}

	public function isValidForStageSelection(): bool
	{
		if ($this->stagesEntityId <= 0 || $this->groupId < 0 || $this->ownerId < 0 || $this->sprintId < 0)
		{
			return false;
		}

		return match ($this->boardMode)
		{
			self::MODE_GROUP => $this->groupId > 0
				&& $this->stagesEntityId === $this->groupId
				&& $this->ownerId === 0
				&& $this->sprintId === 0,
			self::MODE_PERSONAL => $this->ownerId > 0
				&& $this->stagesEntityId === $this->ownerId
				&& $this->sprintId === 0,
			self::MODE_SPRINT => $this->groupId > 0
				&& $this->sprintId > 0
				&& $this->stagesEntityId === $this->sprintId
				&& $this->ownerId === 0,
			default => false,
		};
	}

	public function applyStagesWorkMode(): void
	{
		StagesTable::setWorkMode($this->getStagesWorkMode());
	}

	public function getStages(): array
	{
		$this->applyStagesWorkMode();

		return StagesTable::getStages($this->stagesEntityId);
	}
}
