<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

/**
 * Sharing Entity Types
 * 
 * Defines types of recipients for MCP authorization sharing
 */
enum SharingEntityType: string
{
	case AllUsers = 'all-users';
	case Department = 'department';
	case User = 'user';
	
	/**
	 * Get human-readable description
	 */
	public function getDescription(): string
	{
		return match ($this)
		{
			self::AllUsers => 'All users',
			self::Department => 'Department',
			self::User => 'User',
		};
	}
	
	/**
	 * Get all entity types as array of values
	 * 
	 * @return string[]
	 */
	public static function getAll(): array
	{
		return array_map(fn($case) => $case->value, self::cases());
	}
}

