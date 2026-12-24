<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Config;

final class SimpleRuntimeConfig
{
	public const VERSION = 'simple-agentic-v1';
	public const PROFILE_VERSION = 'simple-agentic-v1';
	public const SEARCH_PROFILE_VERSION = 'simple-search-v1';
	public const HISTORICAL_IMAGE_TOKEN_COST = 282;
	public const MAX_IMAGE_COUNT = 8;

	public const LEGACY_SYSTEM_TYPE_TAG = '__simpleContextSystemType';
	public const SYSTEM_TYPE_CHAT_CONTEXT = 'chat-context';
	public const SYSTEM_TYPE_ACTIVE_ROLE = 'active-role';
	public const SYSTEM_TYPE_SPOTLIGHTING_PREAMBLE = 'spotlighting-preamble';
	public const SYSTEM_TYPE_HISTORY_BOUNDARY = 'history-boundary';
	public const SYSTEM_TYPES = [
		self::SYSTEM_TYPE_CHAT_CONTEXT,
		self::SYSTEM_TYPE_ACTIVE_ROLE,
		self::SYSTEM_TYPE_SPOTLIGHTING_PREAMBLE,
		self::SYSTEM_TYPE_HISTORY_BOUNDARY,
	];

	public const SUPPORTED_IMAGE_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/webp',
		'image/gif',
	];
}
