<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\Result;

/** Runs after OPEN has sent its response and released the user's PHP session. */
final class SaveRecoveryCopyJob
{
	private static array $running = [];

	public function __construct(
		private readonly string $key,
		private readonly \Closure $stage,
	)
	{
	}

	public function __invoke(): ?Result
	{
		if (isset(self::$running[$this->key]))
		{
			return null;
		}

		return SaveRecoveryLock::tryRun('disk_vo_copy_' . md5($this->key), 'disk_vo_copy_worker', function (): ?Result {
			self::$running[$this->key] = true;
			try
			{
				return ($this->stage)();
			}
			finally
			{
				unset(self::$running[$this->key]);
			}
		});
	}
}
