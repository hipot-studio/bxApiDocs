<?php

namespace Bitrix\Bizproc\Api\Request\TaskService;

/**
 * Normalizes ids of a set of tasks the same way for every request about that set: the state of a set is
 * asked for the very ids the set was performed with.
 */
final class TaskIdsNormalizer
{
	/**
	 * @param mixed[] $taskIds ids of any origin; non-numeric and non-positive ones are discarded
	 * @return int[] positive ids without repetitions, in the order of their first appearance
	 */
	public static function normalize(array $taskIds): array
	{
		$normalizedTaskIds = [];
		foreach ($taskIds as $id)
		{
			// the standard ajax client sends form-encoded data, so integers arrive as strings
			if (!is_int($id) && !(is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1))
			{
				continue;
			}

			$taskId = (int)$id;
			if ($taskId > 0)
			{
				$normalizedTaskIds[$taskId] = $taskId;
			}
		}

		return array_values($normalizedTaskIds);
	}
}
