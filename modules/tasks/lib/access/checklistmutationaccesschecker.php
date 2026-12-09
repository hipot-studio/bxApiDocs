<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Access;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Text\Encoding;
use Bitrix\Tasks\Access\Model\ChecklistModel;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\Role\RoleDictionary;

class ChecklistMutationAccessChecker
{
	private const EDIT_FIELDS = [
		'TITLE',
		'PARENT_ID',
		'IS_IMPORTANT',
		'MEMBERS',
		'ATTACHMENTS',
	];
	private const MEMBER_TYPE_BY_CLIENT_NAME = [
		'accomplice' => RoleDictionary::ROLE_ACCOMPLICE,
		'auditor' => RoleDictionary::ROLE_AUDITOR,
	];

	public function __construct(
		private readonly ?TaskAccessController $controller = null,
		private readonly ?AccessibleItem $task = null,
	)
	{
	}

	public function check(array $storedRows, array $submittedRows, int $taskId, int $userId): bool
	{
		$controller = $this->controller ?? TaskAccessController::getInstance($userId);
		$task = $this->task ?? TaskModel::createFromId($taskId);

		if (!$controller->check(ActionDictionary::ACTION_TASK_READ, $task))
		{
			return false;
		}

		$storedById = $this->indexStoredRows($storedRows, $taskId);
		if ($storedById === null)
		{
			return false;
		}

		$delta = $this->findDelta($storedById, $submittedRows);

		if ($delta['added'] && !$controller->check(ActionDictionary::ACTION_CHECKLIST_ADD, $task, new ChecklistModel()))
		{
			return false;
		}

		foreach ($delta['changed'] as $row)
		{
			if (!$controller->check(ActionDictionary::ACTION_CHECKLIST_EDIT, $task, $this->storedModel($row, $taskId)))
			{
				return false;
			}
		}

		foreach ($delta['toggled'] as $row)
		{
			if (!$controller->check(ActionDictionary::ACTION_CHECKLIST_TOGGLE, $task, $this->storedModel($row, $taskId)))
			{
				return false;
			}
		}

		return true;
	}

	public function isUnchanged(array $storedRows, array $submittedRows, int $taskId): bool
	{
		$storedById = $this->indexStoredRows($storedRows, $taskId);
		if ($storedById === null)
		{
			return false;
		}

		$delta = $this->findDelta($storedById, $submittedRows);

		return !$delta['added'] && $delta['changed'] === [] && $delta['toggled'] === [];
	}

	/**
	 * @return array<int, array>|null stored rows by id, null when a row is not a saved item of the task
	 */
	private function indexStoredRows(array $storedRows, int $taskId): ?array
	{
		$storedById = [];
		foreach ($storedRows as $row)
		{
			if (!is_array($row) || (int)($row['ID'] ?? 0) <= 0)
			{
				return null;
			}

			$boundTaskId = $row['TASK_ID'] ?? $row['ENTITY_ID'] ?? null;
			if ((int)$boundTaskId !== $taskId)
			{
				return null;
			}

			$storedById[(int)$row['ID']] = $row;
		}

		return $storedById;
	}

	/**
	 * @return array{added: bool, changed: array<int, array>, toggled: array<int, array>}
	 */
	private function findDelta(array $storedById, array $submittedRows): array
	{
		$added = false;
		$seen = [];
		$changed = [];
		$toggled = [];
		$siblingsByParent = [];

		foreach ($submittedRows as $submitted)
		{
			if (!is_array($submitted))
			{
				continue;
			}

			$rawId = $submitted['ID'] ?? null;
			$id = is_scalar($rawId) ? (int)$rawId : 0;
			$isStored = $id > 0 && isset($storedById[$id]);
			$siblingsByParent[$this->normalize('PARENT_ID', $submitted['PARENT_ID'] ?? null)][] = [
				'ID' => $isStored ? $id : 0,
				'SORT_INDEX' => $submitted['SORT_INDEX'] ?? null,
			];

			if (!$isStored)
			{
				$added = true;

				continue;
			}

			$seen[$id] = true;
			$stored = $storedById[$id];
			foreach (self::EDIT_FIELDS as $field)
			{
				if ($this->normalize($field, $stored[$field] ?? null)
					!== $this->normalize($field, $submitted[$field] ?? null))
				{
					$changed[$id] = $stored;

					break;
				}
			}

			if ($this->normalizeFlag($stored['IS_COMPLETE'] ?? null)
				!== $this->normalizeFlag($submitted['IS_COMPLETE'] ?? null))
			{
				$toggled[$id] = $stored;
			}
		}

		foreach ($this->findReorderedIds($storedById, $siblingsByParent) as $id)
		{
			$changed[$id] ??= $storedById[$id];
		}

		foreach ($storedById as $id => $stored)
		{
			if (!isset($seen[$id]))
			{
				$changed[$id] = $stored;
			}
		}

		return ['added' => $added, 'changed' => $changed, 'toggled' => $toggled];
	}

	/**
	 * A kept item is reordered when it changes places with another kept item under the same parent.
	 * Added and removed items take no part, so the indexes they shift need no edit right.
	 *
	 * @return int[]
	 */
	private function findReorderedIds(array $storedById, array $siblingsByParent): array
	{
		$storedPlaces = $this->getStoredPlaces($storedById);
		$reorderedIds = [];

		foreach ($siblingsByParent as $parentId => $siblings)
		{
			$finalPlaces = $this->getFinalPlaces($siblings);
			$keptByStoredPlace = [];
			foreach ($siblings as $index => $sibling)
			{
				$id = $sibling['ID'];
				if (
					$id > 0
					&& !isset($keptByStoredPlace[$storedPlaces[$id]])
					&& $this->normalize('PARENT_ID', $storedById[$id]['PARENT_ID'] ?? null) === $parentId
				)
				{
					$keptByStoredPlace[$storedPlaces[$id]] = [$id, $finalPlaces[$index]];
				}
			}

			ksort($keptByStoredPlace);
			array_push($reorderedIds, ...$this->findOutOfOrderIds(array_values($keptByStoredPlace)));
		}

		return $reorderedIds;
	}

	/**
	 * @return array<int, int> item id => place, equal indexes keep the order of the storage
	 */
	private function getStoredPlaces(array $storedById): array
	{
		$ids = array_keys($storedById);
		$sortIndexOf = static fn (int $id): int => (int)($storedById[$id]['SORT_INDEX'] ?? 0);
		usort($ids, static fn (int $left, int $right): int => $sortIndexOf($left) <=> $sortIndexOf($right));

		return array_flip($ids);
	}

	/**
	 * Orders siblings the way merge() writes them: by distinct integer indexes, otherwise as the request lists them.
	 *
	 * @return int[]
	 */
	private function getFinalPlaces(array $siblings): array
	{
		$places = [];
		$takenIndexes = [];
		foreach ($siblings as $index => $sibling)
		{
			$sortIndex = filter_var($sibling['SORT_INDEX'], FILTER_VALIDATE_INT);
			if ($sortIndex === false || isset($takenIndexes[$sortIndex]))
			{
				return array_keys($siblings);
			}

			$takenIndexes[$sortIndex] = true;
			$places[$index] = $sortIndex;
		}

		return $places;
	}

	/**
	 * @param array<int, array{0: int, 1: int}> $kept id and final place of each kept sibling, in the stored order
	 * @return int[] ids that end up before a sibling stored ahead of them or after a sibling stored behind them
	 */
	private function findOutOfOrderIds(array $kept): array
	{
		$lowestPlaceBehind = [];
		$lowestPlace = PHP_INT_MAX;
		for ($i = count($kept) - 1; $i >= 0; $i--)
		{
			$lowestPlaceBehind[$i] = $lowestPlace;
			$lowestPlace = min($lowestPlace, $kept[$i][1]);
		}

		$outOfOrderIds = [];
		$highestPlaceAhead = PHP_INT_MIN;
		foreach ($kept as $i => [$id, $place])
		{
			if ($highestPlaceAhead > $place || $lowestPlaceBehind[$i] < $place)
			{
				$outOfOrderIds[] = $id;
			}

			$highestPlaceAhead = max($highestPlaceAhead, $place);
		}

		return $outOfOrderIds;
	}

	private function storedModel(array $row, int $taskId): ChecklistModel
	{
		$ownerId = (int)($row['CREATED_BY'] ?? 0);

		return ChecklistModel::createFromArray([
			'ID' => (int)$row['ID'],
			'ENTITY_ID' => $taskId,
			'CREATED_BY' => $ownerId > 0 ? $ownerId : -1,
		]);
	}

	private function normalize(string $field, mixed $value): mixed
	{
		return match ($field)
		{
			'TITLE' => Encoding::convertEncodingToCurrent((string)$value),
			'PARENT_ID', 'SORT_INDEX' => (int)$value,
			'IS_IMPORTANT' => $this->normalizeFlag($value),
			'MEMBERS' => $this->normalizeMembers($value),
			'ATTACHMENTS' => $this->normalizeAttachments($value),
			default => $value,
		};
	}

	private function normalizeFlag(mixed $value): bool
	{
		return $value === 'Y' || $value === true || $value === 1 || $value === '1';
	}

	private function normalizeMembers(mixed $members): array
	{
		if (!is_array($members))
		{
			return [];
		}

		$normalized = [];
		foreach ($members as $key => $member)
		{
			if (!is_array($member))
			{
				continue;
			}

			$id = (int)($member['ID'] ?? $key);
			$type = $member['TYPE'] ?? null;
			if (is_string($type))
			{
				$type = self::MEMBER_TYPE_BY_CLIENT_NAME[$type] ?? $type;
			}

			$normalized[] = $id . '|' . (is_scalar($type) ? (string)$type : serialize($type));
		}

		sort($normalized);

		return $normalized;
	}

	private function normalizeAttachments(mixed $attachments): array
	{
		if (!is_array($attachments))
		{
			return [];
		}

		$normalized = [];
		$isList = array_is_list($attachments);
		foreach ($attachments as $key => $attachment)
		{
			$attachedId = null;
			$fileId = null;
			if (is_array($attachment))
			{
				$attachedId = $attachment['ATTACHMENT_ID'] ?? $attachment['ID'] ?? null;
				$fileId = $attachment['FILE_ID'] ?? null;
			}

			if ((int)$attachedId > 0)
			{
				$normalized[] = 'attached:' . (int)$attachedId;
			}
			elseif (is_array($attachment) && array_key_exists('ID', $attachment) && $fileId !== null)
			{
				$normalized[] = 'file:' . $this->normalizeFileId($fileId);
			}
			elseif (!$isList && (int)$key > 0)
			{
				$normalized[] = 'attached:' . (int)$key;
			}
			elseif ($fileId !== null)
			{
				$normalized[] = 'file:' . $this->normalizeFileId($fileId);
			}
			elseif (is_scalar($attachment))
			{
				$normalized[] = 'file:' . $this->normalizeFileId($attachment);
			}
			else
			{
				$normalized[] = 'unknown:' . serialize($attachment);
			}
		}

		sort($normalized);

		return $normalized;
	}

	private function normalizeFileId(mixed $fileId): string
	{
		$fileId = (string)$fileId;

		return preg_match('/^n([0-9]+)$/D', $fileId, $matches) === 1 ? $matches[1] : $fileId;
	}
}
