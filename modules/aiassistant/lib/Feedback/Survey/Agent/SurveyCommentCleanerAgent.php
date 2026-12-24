<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Agent;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyFormRepository;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Keeps the free text of the survey no longer than RETENTION_DAYS (PRD section 6): a comment older
 * than that is wiped together with the moment it was written.
 *
 * The form itself stays: the counters of shows, the state and the answer are what the survey is
 * read by, and they carry no words of the user. Only the text goes.
 */
class SurveyCommentCleanerAgent
{
	public const RETENTION_DAYS = 180;
	public const BATCH_SIZE = 100;
	public const MAX_BATCHES_PER_RUN = 10;
	public const MAX_RUN_SECONDS = 1;
	public const CONTINUATION_SECONDS = 60;

	/** A failing batch is one page long, and the log needs the beginning of it, not all of it. */
	public const MAX_REPORTED_IDS = 10;

	public static function clean(): string
	{
		$threshold = static::getRetentionThreshold();
		$deadline = microtime(true) + static::MAX_RUN_SECONDS;
		$repository = static::getRepository();
		$lastId = 0;
		$backlogRemains = false;

		// A stable primary-key page keeps one run bounded after downtime: a full batch means there
		// may be a backlog, so this run asks for a fast continuation.
		for ($batch = 0; $batch < static::MAX_BATCHES_PER_RUN && microtime(true) < $deadline; $batch++)
		{
			$ids = $repository->getIdsWithCommentOlderThan($threshold, $lastId, static::BATCH_SIZE);
			if ($ids === [])
			{
				$backlogRemains = false;
				break;
			}

			$clearResult = static::clearBatch($repository, $ids);
			if (!$clearResult->isSuccess())
			{
				// The rows that kept their text stay under the filter, so the next daily run finds
				// them again from the head of the table. This run ends here instead of walking past
				// them: a database that answers with errors is not to be hammered for ten batches,
				// and a day of waiting is nothing against the retention term.
				static::reportFailure($clearResult, count($ids));
				$backlogRemains = false;
				break;
			}

			$lastId = $ids[array_key_last($ids)];
			if (count($ids) < static::BATCH_SIZE)
			{
				$backlogRemains = false;
				break;
			}

			$backlogRemains = true;
		}

		if ($backlogRemains)
		{
			// Bitrix\Main\Update\Stepper uses this standard CAgent hook to change only the next
			// run; the stored daily interval remains unchanged.
			global $pPERIOD;
			$pPERIOD = static::CONTINUATION_SECONDS;
		}

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}

	protected static function clearBatch(SurveyFormRepository $repository, array $ids): Result
	{
		return $repository->clearComments($ids);
	}

	protected static function reportFailure(Result $result, int $batchSize): void
	{
		$failedIds = (array)($result->getData()[SurveyFormRepository::FAILED_IDS] ?? []);

		static::getTracedLogger()->error('Feedback survey comment cleanup failed', [
			'reason' => 'clear comments failed',
			'failedIds' => implode(',', array_slice($failedIds, 0, static::MAX_REPORTED_IDS)),
			'failedCount' => count($failedIds),
			'batchSize' => $batchSize,
			'errors' => implode('; ', $result->getErrorMessages()),
		]);
	}

	protected static function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected static function getRetentionThreshold(): DateTime
	{
		return (new DateTime())->add('-' . static::RETENTION_DAYS . ' days');
	}

	protected static function getRepository(): SurveyFormRepository
	{
		return new SurveyFormRepository();
	}
}
