<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

/**
 * MCP Source Types
 */
enum McpSourceType: string
{
	case Common = 'common';
	case ComingSoon = 'coming_soon';
	case Marketplace = 'marketplace';
	
	/**
	 * Get human-readable description
	 */
	public function getDescription(): string
	{
		return match ($this)
		{
			self::Common => 'Available to all users',
			self::ComingSoon => 'Coming soon',
			self::Marketplace => 'Marketplace',
		};
	}
	
	/**
	 * Get all source types
	 */
	public static function getAll(): array
	{
		return array_map(fn($case) => $case->value, self::cases());
	}
}
