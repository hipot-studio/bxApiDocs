<?php

namespace Bitrix\Sign\Integration\Ui\EntitySelector;

/**
 * Which sets of a page of the dialog may be read whole within one budget of relations.
 *
 * The composition of a set is read for the whole page at once, under a ceiling on the relations of
 * the query. A set whose composition does not fit under what is left of that ceiling is left out of
 * the read entirely instead of coming back cut: the chip of a set carries the templates the run of
 * the operation is given, so a partial composition would hand out a partial kit and say nothing.
 */
final class FolderCompositionPlan
{
	/**
	 * @param list<int> $folderIds sets whose composition is read whole
	 * @param int $limit relations the read is capped by - exactly what those sets hold
	 */
	private function __construct(
		public readonly array $folderIds,
		public readonly int $limit,
	)
	{
	}

	/**
	 * @param list<int> $folderIds sets of the page, in the order they are shown
	 * @param array<int, int> $countsByFolder relations each set holds
	 * @param int $budget relations the read may not go over
	 */
	public static function within(array $folderIds, array $countsByFolder, int $budget): self
	{
		$planned = [];
		$left = $budget;

		foreach ($folderIds as $folderId)
		{
			$count = $countsByFolder[$folderId] ?? 0;
			// an empty set is nothing to read and nothing to show
			if ($count < 1 || $count > $left)
			{
				continue;
			}

			$planned[] = $folderId;
			$left -= $count;
		}

		return new self($planned, $budget - $left);
	}
}
