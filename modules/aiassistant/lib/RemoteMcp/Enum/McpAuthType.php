<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

/**
 * MCP Authentication Types
 */
enum McpAuthType: string
{
	case Open = 'open';
	case OAuth = 'oauth';
	case ApiKey = 'apiKey';
	case Basic1c = 'basic1c';

	/**
	 * Get human-readable description
	 */
	public function getDescription(): string
	{
		return match ($this)
		{
			self::Open => 'No authentication required',
			self::OAuth => 'OAuth 2.0 authentication',
			self::ApiKey => 'API key authentication',
			self::Basic1c => 'Basic 1c authentication (server, login & password)',
		};
	}
	
	/**
	 * Get all authentication types
	 */
	public static function getAll(): array
	{
		return array_map(fn($case) => $case->value, self::cases());
	}
}
