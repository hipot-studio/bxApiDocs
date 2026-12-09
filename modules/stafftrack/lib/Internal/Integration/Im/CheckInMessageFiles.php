<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im;

use Bitrix\Im\V2\Message;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Internal\Integration\Disk\FileResolver;

class CheckInMessageFiles
{
	private const LOG_PREFIX = 'StaffTrack check-in message files: ';

	public function __construct(private ?FileResolver $resolver = null)
	{
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function readableOf(int $messageId, int $viewerId): array
	{
		if ($messageId <= 0)
		{
			return [];
		}

		try
		{
			return $this->read($messageId, $viewerId);
		}
		catch (\Throwable $exception)
		{
			\AddMessage2Log(
				self::LOG_PREFIX
				. 'messageId=' . $messageId
				. ', error=' . $exception::class
			);

			return [];
		}
	}

	protected function isImAvailable(): bool
	{
		return Loader::includeModule('im');
	}

	protected function loadMessage(int $messageId): ?Message
	{
		$message = new Message($messageId);

		return empty($message->getMessageId()) ? null : $message;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function read(int $messageId, int $viewerId): array
	{
		if (!$this->isImAvailable())
		{
			return [];
		}

		$fileIds = $this->loadMessage($messageId)?->getBlocksBuilder()?->getFiles() ?? [];
		if ($fileIds === [])
		{
			return [];
		}

		$this->resolver ??= new FileResolver();

		return $this->resolver->resolveReadable($fileIds, $viewerId);
	}
}
