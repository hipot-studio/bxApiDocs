<?php

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

enum RunStatus: string
{
	case Waiting = 'waiting';
	case Running = 'running';
	case Deferred = 'deferred';
	case Stopping = 'stopping';
	case Stopped = 'stopped';
	case Done = 'done';
	case Failed = 'failed';
	case Cancelled = 'cancelled';

	public function isActive(): bool
	{
		return match ($this)
		{
			self::Waiting, self::Running, self::Deferred, self::Stopping => true,
			default => false,
		};
	}

	/** @return string[] */
	public static function activeValues(): array
	{
		return array_values(array_map(
			static fn(self $status): string => $status->value,
			array_filter(self::cases(), static fn(self $status): bool => $status->isActive()),
		));
	}
}

