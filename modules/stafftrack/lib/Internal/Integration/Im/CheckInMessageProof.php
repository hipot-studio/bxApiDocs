<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\OpenLineChat;
use Bitrix\Im\V2\Chat\OpenLineLiveChat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Map;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Internal\Integration\Im\Blocks\CheckInMapAction;

class CheckInMessageProof
{
	private const LOG_PREFIX = 'StaffTrack check-in message proof: ';
	private const LINK_BUTTON_TYPE = 'linkButton';

	/**
	 * @param array<int, mixed> $checkInMessageIds
	 */
	public function proves(
		int $viewerId,
		int $employeeId,
		int $checkInId,
		array $checkInMessageIds,
		int $messageId,
		string $blockId,
	): bool
	{
		if ($viewerId <= 0 || $employeeId <= 0 || $checkInId <= 0 || $messageId <= 0 || $blockId === '')
		{
			return false;
		}

		try
		{
			return $this->check($viewerId, $employeeId, $checkInId, $checkInMessageIds, $messageId, $blockId);
		}
		catch (\Throwable $exception)
		{
			\AddMessage2Log(
				self::LOG_PREFIX
				. 'checkInId=' . $checkInId
				. ', messageId=' . $messageId
				. ', error=' . $exception::class
			);

			return false;
		}
	}

	/**
	 * @return array{authorId: int, timestamp: int}|null
	 */
	public function originOf(int $viewerId, int $messageId): ?array
	{
		if ($viewerId <= 0 || $messageId <= 0)
		{
			return null;
		}

		try
		{
			return $this->readOrigin($viewerId, $messageId);
		}
		catch (\Throwable $exception)
		{
			\AddMessage2Log(
				self::LOG_PREFIX
				. 'origin of messageId=' . $messageId
				. ', error=' . $exception::class
			);

			return null;
		}
	}

	protected function isImAvailable(): bool
	{
		return Loader::includeModule('im');
	}

	protected function loadMessage(int $messageId): ?Message
	{
		$message = new Message($messageId);

		return empty($message->getMessageId()) ? null : $message;
	}

	protected function hasAccess(Message $message, int $viewerId): bool
	{
		return $message->checkAccess($viewerId)->isSuccess();
	}

	protected function isOpenLinesChat(Message $message): bool
	{
		$chat = $message->getChat();

		return $chat instanceof OpenLineChat
			|| $chat instanceof OpenLineLiveChat
			|| $chat->getType() === Chat::IM_TYPE_OPEN_LINE
		;
	}

	/**
	 * @param array<int, mixed> $checkInMessageIds
	 */
	private function check(
		int $viewerId,
		int $employeeId,
		int $checkInId,
		array $checkInMessageIds,
		int $messageId,
		string $blockId,
	): bool
	{
		if (!$this->isImAvailable())
		{
			return false;
		}

		$clicked = $this->loadMessage($messageId);
		if ($clicked === null || !$this->hasAccess($clicked, $viewerId) || $this->isOpenLinesChat($clicked))
		{
			return false;
		}

		$params = $clicked->getParams();
		$forwardId = (int)$params->get(Params::FORWARD_ID)->getValue();
		if ($forwardId > 0 && (int)$params->get(Params::FORWARD_USER_ID)->getValue() !== $employeeId)
		{
			return false;
		}

		$originalId = $forwardId > 0 ? $forwardId : $messageId;
		if (!in_array($originalId, array_map('intval', $checkInMessageIds), true))
		{
			return false;
		}

		$original = $originalId === $messageId ? $clicked : $this->loadMessage($originalId);
		if ($original === null || $original->getAuthorId() !== $employeeId)
		{
			return false;
		}

		$block = $clicked->getBlocksBuilder()?->getBlockById($blockId);
		if (!$block instanceof Map)
		{
			return false;
		}

		return self::matchesAction($block->getAction(), $checkInId);
	}

	/**
	 * @return array{authorId: int, timestamp: int}|null
	 */
	private function readOrigin(int $viewerId, int $messageId): ?array
	{
		if (!$this->isImAvailable())
		{
			return null;
		}

		$clicked = $this->loadMessage($messageId);
		if ($clicked === null || !$this->hasAccess($clicked, $viewerId))
		{
			return null;
		}

		$forwardId = (int)$clicked->getParams()->get(Params::FORWARD_ID)->getValue();
		$original = $forwardId > 0 ? $this->loadMessage($forwardId) : $clicked;
		$dateCreate = $original?->getDateCreate();
		if ($original === null || $dateCreate === null)
		{
			return null;
		}

		return [
			'authorId' => $original->getAuthorId(),
			'timestamp' => $dateCreate->getTimestamp(),
		];
	}

	private static function matchesAction(?array $action, int $checkInId): bool
	{
		if ($action === null || ($action['type'] ?? null) !== self::LINK_BUTTON_TYPE)
		{
			return false;
		}

		$url = $action['url'] ?? null;

		return is_string($url) && CheckInMapAction::matchesUrl($url, $checkInId);
	}
}
