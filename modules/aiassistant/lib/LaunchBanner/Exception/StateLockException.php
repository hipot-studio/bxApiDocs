<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Exception;

final class StateLockException extends \RuntimeException
{
	public function __construct(int $userId)
	{
		parent::__construct("Launch banner state lock was not acquired for user {$userId}.");
	}
}
