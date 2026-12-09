<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Event;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;

class CatalogItemEventKeyStore
{
	private const KEY_PREFIX = 'vibecodeconnector_app_event_';
	private const TTL_SECONDS = 172800;

	private readonly StorageInterface $storage;

	public function __construct(?StorageInterface $storage = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	public function lock(string $issuer, string $key): bool
	{
		return $this->acquireLock($this->getName($issuer, $key));
	}

	public function unlock(string $issuer, string $key): void
	{
		$this->releaseLock($this->getName($issuer, $key));
	}

	public function find(string $issuer, string $key): ?string
	{
		$fingerprint = $this->storage->get($this->getName($issuer, $key));

		return is_string($fingerprint) ? $fingerprint : null;
	}

	public function remember(string $issuer, string $key, string $fingerprint): bool
	{
		try
		{
			return $this->storage->set($this->getName($issuer, $key), $fingerprint, self::TTL_SECONDS);
		}
		catch (SystemException)
		{
			return false;
		}
	}

	public function forget(string $issuer, string $key): bool
	{
		try
		{
			return $this->storage->delete($this->getName($issuer, $key));
		}
		catch (SystemException)
		{
			return false;
		}
	}

	protected function acquireLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, 0);
	}

	protected function releaseLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	private function getName(string $issuer, string $key): string
	{
		return self::KEY_PREFIX . hash('sha256', Json::encode([$issuer, $key]));
	}

	public static function fingerprint(int $catalogItemId, string $data): string
	{
		return hash('sha256', $catalogItemId . ':' . $data);
	}
}
