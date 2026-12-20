<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

final class AdminNotificationState
{
	private const TTL = 86400;
	private const KEY_PREFIX = 'vibecodeconnector.ai-limits.notify.';
	private readonly PersistentStorageInterface $storage;

	public function __construct()
	{
		$this->storage = ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	public function getAvailableAt(int $actorId): ?int
	{
		return $this->storage->get(self::KEY_PREFIX . $actorId);
	}

	public function markSent(int $actorId): void
	{
		$availableAt = (new DateTime())->getTimestamp() + self::TTL;
		$this->storage->set(self::KEY_PREFIX . $actorId, $availableAt, self::TTL);
	}

	public function clear(int $actorId): void
	{
		$this->storage->delete(self::KEY_PREFIX . $actorId);
	}
}
