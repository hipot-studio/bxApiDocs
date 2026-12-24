<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\Im\Model\MessageTable;

/** Marks only requests that actually enter the assistant path, not ordinary chat messages. */
final class GroupAiTurnMarker
{
	public function __construct(private readonly MessageParamsRepository $paramsRepository)
	{
	}

	public function markPending(int $chatId, int $messageId, int $authorId): bool
	{
		if ($chatId <= 0 || $messageId <= 0 || $authorId <= 0 || !self::belongsToAuthor($chatId, $messageId, $authorId))
		{
			return false;
		}

		return $this->paramsRepository->transitionParam(
			$messageId,
			$chatId,
			MessageParamsRepository::GROUP_AI_TURN,
			static function (mixed $rawMarker) use ($authorId): ?array {
				if (is_array($rawMarker) && ($rawMarker['authorId'] ?? null) === $authorId)
				{
					if (in_array($rawMarker['status'] ?? null, ['pending', 'active'], true))
					{
						return ['result' => true];
					}
				}

				return ['value' => ['authorId' => $authorId, 'status' => 'pending'], 'result' => true];
			},
		) === true;
	}

	public function markAccepted(int $messageId, int $authorId): bool
	{
		return $this->transitionStatus($messageId, $authorId, 'active');
	}

	/** Use only after a confirmed refusal; unknown transport results remain pending. */
	public function markRefused(int $messageId, int $authorId): bool
	{
		return $this->transitionStatus($messageId, $authorId, 'refused');
	}

	/** @return array{authorId: int, status: 'pending'|'active'|'refused'}|null */
	public function markerOf(int $messageId): ?array
	{
		return self::markerFromParams($this->paramsRepository->getMessageParams($messageId));
	}

	/** @return array{authorId: int, status: 'pending'|'active'|'refused'}|null */
	public static function markerFromParams(array $params): ?array
	{
		$marker = $params[MessageParamsRepository::GROUP_AI_TURN] ?? null;
		if (
			!is_array($marker)
			|| !is_int($marker['authorId'] ?? null)
			|| !in_array($marker['status'] ?? null, ['pending', 'active', 'refused'], true)
		)
		{
			return null;
		}

		return ['authorId' => $marker['authorId'], 'status' => $marker['status']];
	}

	private function transitionStatus(int $messageId, int $authorId, string $status): bool
	{
		if ($messageId <= 0 || $authorId <= 0)
		{
			return false;
		}

		return $this->paramsRepository->transitionParam(
			$messageId,
			null,
			MessageParamsRepository::GROUP_AI_TURN,
			static function (mixed $rawMarker) use ($authorId, $status): ?array {
				if (!is_array($rawMarker) || ($rawMarker['authorId'] ?? null) !== $authorId)
				{
					return null;
				}
				if (($rawMarker['status'] ?? null) === $status)
				{
					return ['result' => true];
				}
				if (($rawMarker['status'] ?? null) !== 'pending')
				{
					return null;
				}

				$rawMarker['status'] = $status;

				return ['value' => $rawMarker, 'result' => true];
			},
		) === true;
	}

	private static function belongsToAuthor(int $chatId, int $messageId, int $authorId): bool
	{
		return MessageTable::getList([
			'select' => ['ID'],
			'filter' => ['=ID' => $messageId, '=CHAT_ID' => $chatId, '=AUTHOR_ID' => $authorId],
			'limit' => 1,
		])->fetch() !== false;
	}
}
