<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\Main\Security\Sign\Signer;

/**
 * DTO for sending a user feedback score to Marta AI Node (API-01 contract)
 * Note: userId is used by the client for request signing and is intentionally
 * excluded from the wire payload (toArray())
 */
final class FeedbackScoreDto
{
	private const SCORE_NAME = 'user_feedback';
	private const DATA_TYPE = 'NUMERIC';

	public function __construct(
		public readonly string $traceId,
		public readonly string $scoreId,
		public readonly int $value,
		public readonly int $userId,
		public readonly ?string $scoreTimestamp = null,
	)
	{
	}

	public static function forVote(string $traceId, int $messageId, MessageVoteValue $vote, int $userId, ?string $scoreTimestamp = null): self
	{
		return new self(
			traceId: $traceId,
			scoreId: self::scoreIdForVote($traceId, $messageId, $userId),
			value: match ($vote)
			{
				MessageVoteValue::Like => 1,
				MessageVoteValue::Dislike => 0,
			},
			userId: $userId,
			scoreTimestamp: $scoreTimestamp,
		);
	}

	public static function scoreIdForVote(string $traceId, int $messageId, int $userId): string
	{
		$subject = $traceId . ':' . $messageId . ':' . $userId;
		$signature = (new Signer())->getSignature($subject, 'aiassistant.feedback');

		return 'feedback:' . $traceId . ':' . $messageId . ':' . $signature;
	}

	public static function legacyScoreIdForVote(string $traceId, int $messageId, int $userId): string
	{
		return 'feedback:' . $traceId . ':' . $messageId . ':' . $userId;
	}

	public function toArray(): array
	{
		$result = [
			'trace_id' => $this->traceId,
			'score_id' => $this->scoreId,
			'name' => self::SCORE_NAME,
			'value' => $this->value,
			'data_type' => self::DATA_TYPE,
		];
		if ($this->scoreTimestamp !== null)
		{
			$result['score_timestamp'] = $this->scoreTimestamp;
		}
		return $result;
	}
}
