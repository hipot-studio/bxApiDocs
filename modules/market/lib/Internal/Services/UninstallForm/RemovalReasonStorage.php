<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Services\UninstallForm;

use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Market\Internal\Services\AiSearch\Visitor;

final class RemovalReasonStorage
{
	public const UNINSTALL_WAIT_TTL = 3600;

	private const KEY_PREFIX = 'market.uninstall_form.removal_reason.';
	private const MAX_KEY_LENGTH = 255;

	private readonly StorageInterface $storage;

	public function __construct(?StorageInterface $storage = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	public function keep(string $appCode, string $reasonCode, string $reasonText, Visitor $visitor): void
	{
		$key = self::KEY_PREFIX . $appCode;
		if ($reasonCode === '' || mb_strlen($key) > self::MAX_KEY_LENGTH)
		{
			return;
		}

		$this->storage->set(
			$key,
			[
				'reasonCode' => $reasonCode,
				'reasonText' => $reasonText,
				'visitorId' => $visitor->getVisitorId(),
				'searchSessionId' => $visitor->getSearchSessionId(),
			],
			self::UNINSTALL_WAIT_TTL,
		);
	}

	public function sendOnAppDeleted(string $appCode): void
	{
		$key = self::KEY_PREFIX . $appCode;
		$record = $this->storage->get($key);
		if (!is_array($record))
		{
			return;
		}

		$this->storage->delete($key);

		(new RemovalEventSender())->sendRemovalReason(
			$appCode,
			$record['reasonCode'],
			$record['reasonText'],
			$record['visitorId'],
			$record['searchSessionId'],
		);
	}
}
