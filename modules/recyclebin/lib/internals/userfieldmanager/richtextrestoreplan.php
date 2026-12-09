<?php

declare(strict_types=1);

namespace Bitrix\Recyclebin\Internals\UserFieldManager;

final readonly class RichTextRestorePlan
{
	public const VERSION = 1;
	public const ACTION_RESTORE = 'restore';
	public const ACTION_SKIP = 'skip';

	private function __construct(
		public int $version,
		public string $action,
		public string|array|null $workingValue,
		public array $registeredFileIds,
		public array $cleanupFileIds,
	)
	{
	}

	public static function restore(string|array $workingValue, array $registeredFileIds): self
	{
		return new self(self::VERSION, self::ACTION_RESTORE, $workingValue, $registeredFileIds, []);
	}

	public static function skip(array $cleanupFileIds): self
	{
		return new self(self::VERSION, self::ACTION_SKIP, null, [], $cleanupFileIds);
	}
}
