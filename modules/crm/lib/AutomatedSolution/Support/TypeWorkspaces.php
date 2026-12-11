<?php

namespace Bitrix\Crm\AutomatedSolution\Support;

/**
 * Invariants of the automated solutions (workplaces) a smart process type is bound to:
 * one primary binding and an ordered list of additional ones.
 */
final class TypeWorkspaces
{
	/**
	 * Drops duplicates and non-positive ids, keeps the order, excludes the primary one from the additional ones.
	 * Without a primary binding the first additional one becomes primary.
	 *
	 * @param int|null $primaryId
	 * @param int[] $additionalIds
	 *
	 * @return array{primary: ?int, additional: int[]}
	 */
	public static function normalize(?int $primaryId, array $additionalIds): array
	{
		$primaryId = ($primaryId !== null && $primaryId > 0) ? $primaryId : null;

		$additional = [];
		foreach ($additionalIds as $id)
		{
			$id = (int)$id;
			if ($id > 0 && $id !== $primaryId && !in_array($id, $additional, true))
			{
				$additional[] = $id;
			}
		}

		if ($primaryId === null && !empty($additional))
		{
			$primaryId = array_shift($additional);
		}

		return [
			'primary' => $primaryId,
			'additional' => $additional,
		];
	}
}
