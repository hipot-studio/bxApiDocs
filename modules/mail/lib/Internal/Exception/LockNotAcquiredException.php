<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Exception;

final class LockNotAcquiredException extends \RuntimeException
{
	public function __construct(private readonly string $lockName)
	{
		parent::__construct('The named lock is held by another process: ' . $lockName);
	}

	public function getLockName(): string
	{
		return $this->lockName;
	}
}
