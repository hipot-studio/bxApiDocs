<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Model\TaskSuggestion\TaskSuggestionRefusalTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;

/**
 * Stepper deletes the marks of a refused offer of the similar tasks that have stopped meaning anything:
 * their pause has long run out and their counter has not reached the disabling one, so the answer of the
 * policy is already the answer of a portal with no mark at all. A mark that turned the offers of its type
 * off is left where it is - deleting it would silently bring the offers back.
 *
 * The rollout flag is not consulted. A portal with the feature off still collects marks of the portals it
 * was on while the feature was on, and outside a request of a user the flag is resolved against no current
 * user at all, so its answer here would not be the answer the feature is gated by.
 */
class TaskSuggestionRefusalCleanupAgent extends Stepper
{
	/**
	 * Days a mark is kept for after the last refusal. Strictly wider than the pause of
	 * Internal\Service\TaskSuggestion\SuggestionPreferenceService: a mark taken away while its pause is
	 * still running would bring the offer back earlier than the person who refused it expects.
	 */
	public const RETENTION_DAYS = 7;

	private const RECORD_LIMIT = 100;

	protected static $moduleId = 'bizproc';

	/**
	 * Run stepper as agent, for periodic runs.
	 */
	public static function runAgent(): string
	{
		self::bind(0);

		return __METHOD__ . '();';
	}

	/**
	 * @inheritDoc
	 */
	public function execute(array &$option)
	{
		$deletedCount = self::deleteExpired(self::RECORD_LIMIT);

		return $deletedCount < self::RECORD_LIMIT ? self::FINISH_EXECUTION : self::CONTINUE_EXECUTION;
	}

	/**
	 * Deletes at most $limit expired marks and reports the size of the batch it took. Every mark the pass
	 * reads is deleted, so the next pass starts where this one stopped without a cursor: the marks it
	 * leaves behind are the disabled ones, and those the database filters out instead of handing them over
	 * again. No order either - with no cursor to keep, which expired marks a pass takes first changes
	 * nothing, while ordering the range costs a sort of it.
	 */
	public static function deleteExpired(int $limit): int
	{
		$expiredBefore = (new DateTime())->add('-' . self::RETENTION_DAYS . ' days');

		$rows = TaskSuggestionRefusalTable::query()
			->setSelect(['ID'])
			->where('REFUSAL_COUNT', '<', TaskSuggestionRefusalTable::DISABLING_REFUSAL_COUNT)
			->where('LAST_REFUSED_AT', '<', $expiredBefore)
			->setLimit($limit)
			->fetchAll()
		;

		if ($rows === [])
		{
			return 0;
		}

		TaskSuggestionRefusalTable::deleteByFilter(['@ID' => array_column($rows, 'ID')]);

		return count($rows);
	}
}
