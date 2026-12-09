<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

use Bitrix\Main\Type\Collection;

/**
 * Groups the records of a journal sample by activity and text: the most frequent failure of a template comes
 * first.
 */
final class JournalSummaryBuilder
{
	/**
	 * A cut note is told apart by the hash of its whole text, so that texts sharing the start are not one group.
	 */
	public static function groupKey(array $record): string
	{
		$noteHash = (string)($record['noteHash'] ?? '');

		return md5(
			$record['actionName'] . "\n" . trim($record['note']) . ($noteHash !== '' ? "\n" . $noteHash : '')
		);
	}

	/**
	 * @param array $records {@see JournalSample::$records}
	 *
	 * @return list<array{key:string, actionName:string, actionTitle:string, note:string, count:int, processCount:int, first:int, last:int}>
	 */
	public function build(array $records): array
	{
		$groups = [];
		$processesByGroup = [];

		foreach ($records as $record)
		{
			$key = self::groupKey($record);
			$modified = (int)$record['modified'];

			if (!isset($groups[$key]))
			{
				$groups[$key] = [
					'key' => $key,
					'actionName' => $record['actionName'],
					'actionTitle' => $record['actionTitle'],
					'note' => trim($record['note']),
					'count' => 0,
					'processCount' => 0,
					'first' => $modified,
					'last' => $modified,
				];
			}

			$group = &$groups[$key];
			$group['count']++;
			$group['first'] = min($group['first'], $modified);
			$group['last'] = max($group['last'], $modified);
			unset($group);

			$processesByGroup[$key][$record['workflowId']] = true;
		}

		foreach ($processesByGroup as $key => $processes)
		{
			$groups[$key]['processCount'] = count($processes);
		}

		$summary = array_values($groups);
		Collection::sortByColumn($summary, ['count' => SORT_DESC, 'last' => SORT_DESC]);

		return $summary;
	}
}
