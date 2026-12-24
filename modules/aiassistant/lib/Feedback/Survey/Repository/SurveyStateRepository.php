<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Repository;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyState;
use Bitrix\AiAssistant\Feedback\Survey\Model\SurveyStateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * State of the participation of a user in a survey version: one row per user and version.
 */
class SurveyStateRepository
{
	public const ERROR_STATE_NOT_FOUND = 'SURVEY_STATE_NOT_FOUND';

	/**
	 * How many runs of one user are remembered. The callbacks of a user arrive one after another
	 * within one conversation, so a handful of them is enough to recognize a repeat, and the whole
	 * history fits one short column.
	 */
	private const RECENT_RUN_LIMIT = 5;

	private const RUN_LOCK_PREFIX = 'aiassistant_feedback_survey_run_';
	private const LOCK_TIMEOUT = 5;

	public function get(int $userId, SurveyVersion $version): ?SurveyState
	{
		return $this->getByCode($userId, $version->code, $version->version);
	}

	/**
	 * The state of a survey named by its code and version and not by the configuration.
	 *
	 * A form outlives the configuration it was built from, and the counters of the user belong to
	 * the version the form was delivered under: the show of an old form may not be counted on the
	 * row of the version that replaced it.
	 */
	public function getByCode(int $userId, string $surveyCode, int $surveyVersion): ?SurveyState
	{
		$row = SurveyStateTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->where('SURVEY_CODE', $surveyCode)
			->where('SURVEY_VERSION', $surveyVersion)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : SurveyState::fromRow($row);
	}

	/**
	 * Counts the attempt of the survey the user has just spent by reading the form (AC-033).
	 *
	 * Only the first show of a form gets here - the reading of the same message again, on any
	 * device, changes nothing - so the counter grows once per form and the moment of the show is
	 * the moment of that first reading.
	 *
	 * @return Result data `attempt` - the number of the attempt this show has become
	 */
	public function registerShow(int $userId, string $surveyCode, int $surveyVersion): Result
	{
		$state = $this->getByCode($userId, $surveyCode, $surveyVersion);
		if ($state === null)
		{
			return (new Result())->addError(
				new Error('Survey state is not found', self::ERROR_STATE_NOT_FOUND),
			);
		}

		$attempt = $state->attemptCount + 1;

		$updateResult = SurveyStateTable::update(
			$this->primaryOf($userId, $surveyCode, $surveyVersion),
			[
				'ATTEMPT_COUNT' => $attempt,
				'LAST_SHOWN_AT' => new DateTime(),
			],
		);

		if (!$updateResult->isSuccess())
		{
			return $updateResult;
		}

		$result = new Result();
		$result->setData(['attempt' => $attempt]);

		return $result;
	}

	/**
	 * Counts one more successfully finished run of the user.
	 *
	 * The callback of a run can arrive more than once and the callbacks of two runs of one user are
	 * handled in parallel, so the counting is done twice defensively: the decision is taken under a
	 * named lock over the user and the version, and the counter itself grows by an expression of the
	 * database and not by a value read beforehand.
	 *
	 * A repeat is recognized by the history of the last runs and not by the last one alone: the
	 * callback of a run may arrive again after another run has already been counted, and a single
	 * identifier cannot tell that from a new run. The history is read and written as one value, so
	 * outside the lock it may not be decided upon at all: two callbacks would read the same history
	 * and write it one over the other, and a repeat that fell out of it would then be counted as a
	 * new run - the survey would be offered earlier than the user has earned it. A run that could
	 * not be counted is worth less than that: it delays the survey by one run and is written down
	 * in the log.
	 */
	public function incrementSuccessRun(int $userId, SurveyVersion $version, string $runId): SurveyState
	{
		$lockKey = $this->runLockKey($userId, $version);
		if (!$this->acquireRunLock($lockKey))
		{
			$this->getTracedLogger()->warning(
				'Feedback survey run is not counted: the run lock is busy',
				[
					'userId' => $userId,
					'surveyCode' => $version->code,
					'surveyVersion' => $version->version,
					'runId' => $runId,
					'lockTimeout' => self::LOCK_TIMEOUT,
				],
			);

			return $this->get($userId, $version)
				?? new SurveyState($userId, $version->code, $version->version)
			;
		}

		try
		{
			return $this->countSuccessRun($userId, $version, $runId);
		}
		finally
		{
			$this->releaseRunLock($lockKey);
		}
	}

	public function saveAnswer(int $userId, SurveyVersion $version, string $answerValue): Result
	{
		return $this->saveAnswerByCode($userId, $version->code, $version->version, $answerValue);
	}

	/**
	 * The answer written on the version named by the form and not by the configuration: a form
	 * outlives the version it was built under, and a late answer to it belongs to that version
	 * whether it is still the active one or not.
	 */
	public function saveAnswerByCode(
		int $userId,
		string $surveyCode,
		int $surveyVersion,
		string $answerValue,
	): Result
	{
		if ($this->getByCode($userId, $surveyCode, $surveyVersion) === null)
		{
			return (new Result())->addError(
				new Error('Survey state is not found', self::ERROR_STATE_NOT_FOUND),
			);
		}

		$now = new DateTime();

		// An answer ends the participation of the user in this version: the comment step continues
		// on the form, and the survey is not offered again.
		return SurveyStateTable::update(
			$this->primaryOf($userId, $surveyCode, $surveyVersion),
			[
				'ANSWER_VALUE' => $answerValue,
				'ANSWER_SAVED_AT' => $now,
				'COMPLETED_AT' => $now,
			],
		);
	}

	public function postpone(int $userId, SurveyVersion $version, DateTime $nextAllowedAt): Result
	{
		if ($this->get($userId, $version) === null)
		{
			return (new Result())->addError(
				new Error('Survey state is not found', self::ERROR_STATE_NOT_FOUND),
			);
		}

		return SurveyStateTable::update(
			$this->primary($userId, $version),
			['NEXT_ALLOWED_AT' => $nextAllowedAt],
		);
	}

	private function countSuccessRun(int $userId, SurveyVersion $version, string $runId): SurveyState
	{
		$state = $this->get($userId, $version);

		if ($state === null)
		{
			$state = $this->createFirstRun($userId, $version, $runId);
			if ($state !== null)
			{
				return $state;
			}

			$state = $this->get($userId, $version);
			if ($state === null)
			{
				return new SurveyState($userId, $version->code, $version->version);
			}
		}

		if (in_array($runId, $state->recentRunIds, true))
		{
			return $state;
		}

		SurveyStateTable::update(
			$this->primary($userId, $version),
			[
				'SUCCESS_RUN_COUNT' => new SqlExpression('?# + 1', 'SUCCESS_RUN_COUNT'),
				'LAST_RUN_ID' => $runId,
				'RECENT_RUN_IDS' => $this->packRecentRunIds($runId, $state->recentRunIds),
			],
		);

		return $this->get($userId, $version) ?? $state;
	}

	private function createFirstRun(int $userId, SurveyVersion $version, string $runId): ?SurveyState
	{
		$state = new SurveyState(
			$userId,
			$version->code,
			$version->version,
			successRunCount: 1,
			lastRunId: $runId,
			recentRunIds: [$runId],
		);

		try
		{
			$addResult = SurveyStateTable::add([
				'USER_ID' => $userId,
				'SURVEY_CODE' => $version->code,
				'SURVEY_VERSION' => $version->version,
				'SUCCESS_RUN_COUNT' => 1,
				'LAST_RUN_ID' => $runId,
				'RECENT_RUN_IDS' => $this->packRecentRunIds($runId, []),
			]);
		}
		catch (SqlQueryException)
		{
			// The row has been inserted by a parallel callback of the same user.
			return null;
		}

		return $addResult->isSuccess() ? $state : null;
	}

	/**
	 * The history is written as one short list, newest first, and is cut to the runs that fit the
	 * column. A comma is the separator, so an identifier carrying one is remembered by the last run
	 * alone - the identifier of a run is the context of the portal, a uuid, and never carries one.
	 *
	 * @param list<string> $recentRunIds
	 */
	private function packRecentRunIds(string $runId, array $recentRunIds): string
	{
		$history = array_merge(
			str_contains($runId, ',') ? [] : [$runId],
			array_filter(
				$recentRunIds,
				static fn(string $stored): bool => $stored !== $runId && !str_contains($stored, ','),
			),
		);

		return implode(',', array_slice($history, 0, self::RECENT_RUN_LIMIT));
	}

	protected function acquireRunLock(string $lockKey): bool
	{
		return Application::getConnection()->lock($lockKey, self::LOCK_TIMEOUT);
	}

	protected function releaseRunLock(string $lockKey): void
	{
		Application::getConnection()->unlock($lockKey);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	/**
	 * The name of the lock is limited in length by the database, so the code of the survey enters it
	 * as a digest: the user and the version are what tell one row from another anyway.
	 */
	private function runLockKey(int $userId, SurveyVersion $version): string
	{
		return self::RUN_LOCK_PREFIX . $userId . '_' . substr(md5($version->code), 0, 8) . '_' . $version->version;
	}

	/**
	 * @return array<string, int|string>
	 */
	private function primary(int $userId, SurveyVersion $version): array
	{
		return $this->primaryOf($userId, $version->code, $version->version);
	}

	/**
	 * @return array<string, int|string>
	 */
	private function primaryOf(int $userId, string $surveyCode, int $surveyVersion): array
	{
		return [
			'USER_ID' => $userId,
			'SURVEY_CODE' => $surveyCode,
			'SURVEY_VERSION' => $surveyVersion,
		];
	}
}
