<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Dto;

use Bitrix\Main\Type\DateTime;

/**
 * One survey form delivered with an answer of the agent.
 */
final class SurveyForm
{
	public const STATE_ACTIVE = 'active';
	public const STATE_POSTPONED = 'postponed';
	public const STATE_ANSWERED = 'answered';
	public const STATE_SKIPPED = 'skipped';
	public const STATE_COMPLETED = 'completed';

	public function __construct(
		public readonly string $formId,
		public readonly int $userId,
		public readonly string $surveyCode,
		public readonly int $surveyVersion,
		public readonly ?int $id = null,
		public readonly ?int $chatId = null,
		public readonly ?int $messageId = null,
		public readonly ?string $blockId = null,
		public readonly ?string $runId = null,
		public readonly string $state = self::STATE_ACTIVE,
		public readonly ?DateTime $deliveredAt = null,
		public readonly ?DateTime $firstShownAt = null,
		public readonly ?string $answerValue = null,
		public readonly ?DateTime $answerSavedAt = null,
		public readonly ?string $comment = null,
		public readonly ?DateTime $commentSavedAt = null,
		public readonly ?string $platform = null,
		public readonly ?string $surface = null,
		public readonly ?string $os = null,
		/** The generation the form was handed out with: 32 hex, or nothing when the run had none. */
		public readonly ?string $traceId = null,
	)
	{
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function fromRow(array $row): self
	{
		return new self(
			(string)$row['FORM_ID'],
			(int)$row['USER_ID'],
			(string)$row['SURVEY_CODE'],
			(int)$row['SURVEY_VERSION'],
			isset($row['ID']) ? (int)$row['ID'] : null,
			isset($row['CHAT_ID']) ? (int)$row['CHAT_ID'] : null,
			isset($row['MESSAGE_ID']) ? (int)$row['MESSAGE_ID'] : null,
			isset($row['BLOCK_ID']) ? (string)$row['BLOCK_ID'] : null,
			isset($row['RUN_ID']) ? (string)$row['RUN_ID'] : null,
			(string)($row['STATE'] ?? self::STATE_ACTIVE),
			$row['DELIVERED_AT'] ?? null,
			$row['FIRST_SHOWN_AT'] ?? null,
			isset($row['ANSWER_VALUE']) ? (string)$row['ANSWER_VALUE'] : null,
			$row['ANSWER_SAVED_AT'] ?? null,
			isset($row['COMMENT']) ? (string)$row['COMMENT'] : null,
			$row['COMMENT_SAVED_AT'] ?? null,
			isset($row['PLATFORM']) ? (string)$row['PLATFORM'] : null,
			isset($row['SURFACE']) ? (string)$row['SURFACE'] : null,
			isset($row['OS']) ? (string)$row['OS'] : null,
			isset($row['TRACE_ID']) ? (string)$row['TRACE_ID'] : null,
		);
	}

	public function isActive(): bool
	{
		return $this->state === self::STATE_ACTIVE;
	}

	/**
	 * Whether the user has written anything: the comment step is closed by an empty text as well,
	 * and such a form counts as a form without a comment everywhere it is reported.
	 */
	public function hasComment(): bool
	{
		return $this->comment !== null && trim($this->comment) !== '';
	}
}
