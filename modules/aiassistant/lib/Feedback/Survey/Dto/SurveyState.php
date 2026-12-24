<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Dto;

use Bitrix\Main\Type\DateTime;

/**
 * Participation of one user in one survey version.
 */
final class SurveyState
{
	/**
	 * @param list<string> $recentRunIds the last runs the counter grew on, newest first
	 */
	public function __construct(
		public readonly int $userId,
		public readonly string $surveyCode,
		public readonly int $surveyVersion,
		public readonly int $sampleBucket = 0,
		public readonly int $successRunCount = 0,
		public readonly ?string $lastRunId = null,
		public readonly array $recentRunIds = [],
		public readonly int $attemptCount = 0,
		public readonly ?DateTime $lastShownAt = null,
		public readonly ?DateTime $nextAllowedAt = null,
		public readonly ?string $answerValue = null,
		public readonly ?DateTime $answerSavedAt = null,
		public readonly ?DateTime $completedAt = null,
	)
	{
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function fromRow(array $row): self
	{
		return new self(
			(int)$row['USER_ID'],
			(string)$row['SURVEY_CODE'],
			(int)$row['SURVEY_VERSION'],
			(int)($row['SAMPLE_BUCKET'] ?? 0),
			(int)($row['SUCCESS_RUN_COUNT'] ?? 0),
			isset($row['LAST_RUN_ID']) ? (string)$row['LAST_RUN_ID'] : null,
			self::readRecentRunIds($row),
			(int)($row['ATTEMPT_COUNT'] ?? 0),
			$row['LAST_SHOWN_AT'] ?? null,
			$row['NEXT_ALLOWED_AT'] ?? null,
			isset($row['ANSWER_VALUE']) ? (string)$row['ANSWER_VALUE'] : null,
			$row['ANSWER_SAVED_AT'] ?? null,
			$row['COMPLETED_AT'] ?? null,
		);
	}

	public function isCompleted(): bool
	{
		return $this->completedAt !== null;
	}

	/**
	 * The history of the runs the counter grew on. Rows written before the history existed carry
	 * the last run alone, so their idempotency stays exactly what it was.
	 *
	 * @param array<string, mixed> $row
	 *
	 * @return list<string>
	 */
	private static function readRecentRunIds(array $row): array
	{
		$stored = isset($row['RECENT_RUN_IDS']) ? trim((string)$row['RECENT_RUN_IDS']) : '';
		if ($stored === '')
		{
			$lastRunId = isset($row['LAST_RUN_ID']) ? (string)$row['LAST_RUN_ID'] : '';

			return $lastRunId === '' ? [] : [$lastRunId];
		}

		return array_values(array_filter(explode(',', $stored), static fn(string $runId): bool => $runId !== ''));
	}
}
