<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Tasks\Control\Group\StageBoardContext;

final class TaskSelection
{
	public const MODE_EXPLICIT = 'explicit';
	public const MODE_STAGE = 'stage';
	public const PURPOSE_GROUP_ACTION = 'groupAction';
	public const PURPOSE_DELETE_STAGE = 'deleteStage';

	public const ERROR_INVALID_MODE = 'TASKS_GROUP_ACTION_SELECTION_INVALID_MODE';
	public const ERROR_INVALID_ID = 'TASKS_GROUP_ACTION_SELECTION_INVALID_ID';
	public const ERROR_MIXED_MODES = 'TASKS_GROUP_ACTION_SELECTION_MIXED_MODES';
	public const ERROR_WHOLE_BOARD = 'TASKS_GROUP_ACTION_SELECTION_WHOLE_BOARD';
	public const ERROR_UNSUPPORTED_BOARD = 'TASKS_GROUP_ACTION_SELECTION_UNSUPPORTED_BOARD';
	public const ERROR_FILTER_NOT_ALLOWED = 'TASKS_GROUP_ACTION_SELECTION_FILTER_NOT_ALLOWED';
	public const ERROR_INVALID_PURPOSE = 'TASKS_GROUP_ACTION_SELECTION_INVALID_PURPOSE';

	private const STAGE_FIELDS = [
		'sourceStageId',
		'parentTaskId',
	];

	private function __construct(
		public readonly string $mode,
		public readonly array $taskIds = [],
		public readonly ?StageBoardContext $boardContext = null,
		public readonly int $sourceStageId = 0,
		public readonly string $purpose = self::PURPOSE_GROUP_ACTION,
		public readonly int $parentTaskId = 0,
	)
	{
	}

	/**
	 * Normalizes an explicit or a stage-wide task selection without loading tasks.
	 *
	 * @param array $data
	 * @return Result
	 */
	public static function fromRequest(array $data): Result
	{
		$result = new Result();
		if (self::isWholeBoardSelection($data['forAll'] ?? null))
		{
			return $result->addError(self::createError(self::ERROR_WHOLE_BOARD));
		}

		if (array_key_exists('filter', $data))
		{
			return $result->addError(self::createError(self::ERROR_FILTER_NOT_ALLOWED));
		}
		if (array_key_exists('purpose', $data))
		{
			return $result->addError(self::createError(self::ERROR_INVALID_PURPOSE));
		}

		$mode = $data['selectionMode'] ?? self::MODE_EXPLICIT;
		if (!is_string($mode) || !in_array($mode, [self::MODE_EXPLICIT, self::MODE_STAGE], true))
		{
			return $result->addError(self::createError(self::ERROR_INVALID_MODE));
		}

		return $mode === self::MODE_STAGE
			? self::createStageFromRequest($data, $result)
			: self::createExplicitFromRequest($data, $result);
	}

	/**
	 * Creates an already normalized explicit selection.
	 *
	 * @param array<int, int> $taskIds
	 * @return self
	 */
	public static function createExplicit(array $taskIds): self
	{
		return new self(self::MODE_EXPLICIT, $taskIds);
	}

	/**
	 * Creates an already normalized stage selection.
	 *
	 * @param StageBoardContext $context
	 * @param int $sourceStageId
	 * @param int $parentTaskId
	 * @return self
	 */
	public static function createStage(
		StageBoardContext $context,
		int $sourceStageId,
		string $purpose,
		int $parentTaskId = 0,
	): self
	{
		return new self(
			self::MODE_STAGE,
			boardContext: $context,
			sourceStageId: $sourceStageId,
			purpose: $purpose,
			parentTaskId: $parentTaskId,
		);
	}

	public function isExplicit(): bool
	{
		return $this->mode === self::MODE_EXPLICIT;
	}

	public function isStage(): bool
	{
		return $this->mode === self::MODE_STAGE;
	}

	private static function createExplicitFromRequest(array $data, Result $result): Result
	{
		foreach (self::STAGE_FIELDS as $field)
		{
			if (array_key_exists($field, $data))
			{
				return $result->addError(self::createError(self::ERROR_MIXED_MODES));
			}
		}

		$selectedIds = $data['selectedIds'] ?? null;
		if (!is_array($selectedIds) || $selectedIds === [])
		{
			return $result->addError(self::createError(self::ERROR_INVALID_ID));
		}

		$taskIds = self::normalizeIds($selectedIds);
		if ($taskIds === null)
		{
			return $result->addError(self::createError(self::ERROR_INVALID_ID));
		}

		$result->setData(['selection' => self::createExplicit($taskIds)]);

		return $result;
	}

	private static function createStageFromRequest(array $data, Result $result): Result
	{
		if (isset($data['selectedIds']) && $data['selectedIds'] !== [])
		{
			return $result->addError(self::createError(self::ERROR_MIXED_MODES));
		}

		$boardMode = $data['boardMode'] ?? null;
		if (!is_string($boardMode) || !StageBoardContext::isKnownMode($boardMode))
		{
			return $result->addError(self::createError(self::ERROR_INVALID_MODE));
		}

		if ($boardMode === StageBoardContext::MODE_TIMELINE)
		{
			return $result->addError(self::createError(self::ERROR_UNSUPPORTED_BOARD));
		}

		$sourceStageId = self::normalizePositiveId($data['sourceStageId'] ?? null);
		$stagesEntityId = self::normalizePositiveId($data['stagesEntityId'] ?? null);
		$groupId = self::normalizeOptionalId($data['groupId'] ?? 0);
		$ownerId = self::normalizeOptionalId($data['ownerId'] ?? 0);
		$sprintId = self::normalizeOptionalId($data['sprintId'] ?? 0);
		$parentTaskId = self::normalizeOptionalId($data['parentTaskId'] ?? 0);
		if (
			$sourceStageId === null
			|| $stagesEntityId === null
			|| $groupId === null
			|| $ownerId === null
			|| $sprintId === null
			|| $parentTaskId === null
		)
		{
			return $result->addError(self::createError(self::ERROR_INVALID_ID));
		}

		$context = new StageBoardContext(
			stagesEntityId: $stagesEntityId,
			boardMode: $boardMode,
			groupId: $groupId,
			ownerId: $ownerId,
			sprintId: $sprintId,
		);
		$result->setData([
			'selection' => self::createStage(
				$context,
				$sourceStageId,
				self::PURPOSE_GROUP_ACTION,
				$parentTaskId,
			),
		]);

		return $result;
	}

	private static function normalizeIds(array $ids): ?array
	{
		$normalizedIds = [];
		foreach ($ids as $id)
		{
			$normalizedId = self::normalizePositiveId($id);
			if ($normalizedId === null)
			{
				return null;
			}

			$normalizedIds[$normalizedId] = $normalizedId;
		}

		return array_values($normalizedIds);
	}

	private static function normalizeOptionalId(mixed $id): ?int
	{
		if ($id === 0 || $id === '0' || $id === null || $id === '')
		{
			return 0;
		}

		return self::normalizePositiveId($id);
	}

	private static function normalizePositiveId(mixed $id): ?int
	{
		if (is_int($id))
		{
			return $id > 0 ? $id : null;
		}

		if (
			!is_string($id)
			|| preg_match('/^[1-9][0-9]*$/D', $id) !== 1
			|| (string)(int)$id !== $id
		)
		{
			return null;
		}

		return (int)$id;
	}

	private static function isWholeBoardSelection(mixed $forAll): bool
	{
		return !in_array($forAll, [null, false, 0, '0', 'N', ''], true);
	}

	private static function createError(string $code): Error
	{
		return new Error('Task selection is invalid.', $code);
	}
}
