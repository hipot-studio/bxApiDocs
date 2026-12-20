<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Search;

/**
 * Immutable IM address captured before domain metadata disappears.
 */
final class DeletionAddress
{
	public const CHAT = 'chat';
	public const POST = 'post';
	public const AUTHOR = 'author';
	public const HISTORY = 'history';

	private const KEY_PREFIX = 'delete';

	private function __construct(
		public readonly string $type,
		public readonly int $id,
		public readonly string $postKey,
		public readonly string $boundaryKey = '',
	)
	{}

	public static function ofChat(int $chatId): ?self
	{
		return $chatId > 0 ? new self(self::CHAT, $chatId, '') : null;
	}

	public static function ofPost(int $channelChatId, string $postKey): ?self
	{
		return $channelChatId > 0 && $postKey !== '' ? new self(self::POST, $channelChatId, $postKey) : null;
	}

	public static function ofAuthor(int $userId): ?self
	{
		return $userId > 0 ? new self(self::AUTHOR, $userId, '') : null;
	}

	/**
	 * Entries of a chat standing below a history boundary: the messages a member cleared away and that
	 * were taken out of the database with them.
	 */
	public static function ofHistoryBelow(int $chatId, string $boundaryKey): ?self
	{
		return $chatId > 0 && $boundaryKey !== '' ? new self(self::HISTORY, $chatId, '', $boundaryKey) : null;
	}

	/** Returns a public search filter scoped by the adapter to module im. */
	public function toFilter(): array
	{
		return match ($this->type)
		{
			self::CHAT => ['=PARAM1' => (string)$this->id],
			self::POST => [
				'=PARAM1' => (string)$this->id,
				'=PARAM2' => $this->postKey,
			],
			self::HISTORY => [
				'=PARAM1' => (string)$this->id,
				'<PARAM2' => $this->boundaryKey,
			],
			self::AUTHOR => [
				'=USER_ID' => $this->id,
				'=ENTITY_ID' => $this->id,
				'=ENTITY_TYPE_ID' => 'im_user',
			],
		};
	}

	/** Identity used to deduplicate anchors within one request-end deletion. */
	public function getKey(): string
	{
		$key = self::KEY_PREFIX . ':' . $this->type . ':' . $this->id;
		$qualifier = $this->postKey === '' ? $this->boundaryKey : $this->postKey;

		return $qualifier === '' ? $key : $key . ':' . $qualifier;
	}
}
