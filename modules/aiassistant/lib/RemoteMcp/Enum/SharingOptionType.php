<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

/**
 * Sharing Option Types
 * 
 * Defines whether authorization is created for self, shared with others, or used by agents
 */
enum SharingOptionType: string
{
	case Self = 'self';
	case Others = 'others';
	case Agent = 'agent';
	
	/**
	 * Get human-readable description
	 */
	public function getDescription(): string
	{
		return match ($this)
		{
			self::Self => 'For myself',
			self::Others => 'For others',
			self::Agent => 'Connection for agent',
		};
	}
	
	/**
	 * Get all option types as array of values
	 * 
	 * @return string[]
	 */
	public static function getAll(): array
	{
		return array_map(fn($case) => $case->value, self::cases());
	}
}

