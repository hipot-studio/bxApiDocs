<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Config;

use Bitrix\Main\Config\Option;

class ChatConfig
{
	private const MODULE_ID = 'aiassistant';
	public const MAX_TOKEN_COUNT_OPTION = 'chat_history_max_token_count';
	public const HISTORY_BOUNDARY_MARKER_OPTION = 'chat_history_boundary_marker';

	/**
	 * Page size per DB fetch when assembling the chat history
	 */
	public const MAX_MESSAGE_COUNT = 100;

	/**
	 * Absolute upper bound on the number of messages assembled across all pages
	 */
	public const MAX_MESSAGE_COUNT_HARD_CEILING = 1000;

	/**
	 * Default maximum total token count of the chat history fed into the model.
	 * Effective value can be overridden per-portal via the {@see self::MAX_TOKEN_COUNT_OPTION} option.
	 */
	public const MAX_TOKEN_COUNT = 10000;

	/**
	 * Maximum number of messages for searching related errors
	 */
	public const MAX_ERROR_SEARCH_COUNT = 50;

	public static function getMaxTokenCount(): int
	{
		$value = (int)Option::get(self::MODULE_ID, self::MAX_TOKEN_COUNT_OPTION, self::MAX_TOKEN_COUNT);

		return $value > 0 ? $value : self::MAX_TOKEN_COUNT;
	}

	public static function isHistoryBoundaryMarkerEnabled(): bool
	{
		return Option::get(self::MODULE_ID, self::HISTORY_BOUNDARY_MARKER_OPTION, 'Y') === 'Y';
	}
}
