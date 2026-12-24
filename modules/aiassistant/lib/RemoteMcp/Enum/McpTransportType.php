<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Enum;

enum McpTransportType: string
{
	case Http = 'http';
	case Sse = 'sse';

	/**
	 * Get human-readable description
	 */
	public function getDescription(): string
	{
		return match ($this)
		{
			self::Http => 'Streamable HTTP',
			self::Sse => 'Server-Sent Events',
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
