<?php

namespace Bitrix\AiAssistant\Facade;

use Bitrix\Imbot\Bot\SupportService;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\UserTable;
use CUser;

class User
{
	private const DEFAULT_LANG = 'en';
	private const CACHE_DIR = '/aiassistant/user';

	/** @var array<int, array|null> Request-scoped cache of b_user rows keyed by user id. */
	private static array $userRowCache = [];

	/**
	 * Returns main module's USER instance.
	 *
	 * @return CUser|null
	 */
	public static function getInstance(): ?CUser
	{
		return $GLOBALS['USER'] ?? null;
	}

	/**
	 * Returns current user id.
	 *
	 * @return int
	 */
	public static function getCurrentUserId(): int
	{
		$userInstance = self::getInstance();
		if (empty($userInstance))
		{
			return 0;
		}

		return $userInstance->getId();
	}



	/**
	 * Returns true if current user is admin.
	 *
	 * @return bool
	 */
	public static function isAdmin(): bool
	{
		$user = self::getInstance();
		if ($user === null)
		{
			return false;
		}

		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			return $user->canDoOperation('bitrix24_config');
		}

		return $user->isAdmin();
	}

	/**
	 * Returns User's Language.
	 *
	 * @return string
	 */
	public static function getUserLanguage(): string
	{
		return LANGUAGE_ID ?? static::DEFAULT_LANG;
	}

	public static function getUserDataForContextById(int $userId): array
	{
		if ($userId <= 0)
		{
			throw new ArgumentException('User ID must be positive');
		}

		$row = self::loadUserRow($userId);
		if ($row === null)
		{
			throw new ObjectNotFoundException("User with ID {$userId} not found");
		}

		$name = trim((string)($row['NAME'] ?? '') . ' ' . (string)($row['LAST_NAME'] ?? ''));

		return [
			'id' => $userId,
			'name' => $name,
			'locale' => ($row['LANGUAGE_ID'] ?? '') ?: self::DEFAULT_LANG,
			'timezone' => ($row['TIME_ZONE'] ?? '') ?: 'UTC',
		];
	}

	/**
	 * Returns the user's explicitly set interface language id, or null when unset.
	 *
	 * Unlike getUserDataForContextById() an empty value is not coalesced to a default
	 * and a missing user does not throw — an empty result means "no explicit user
	 * language", so callers can fall back to the portal language.
	 */
	public static function getExplicitLanguageId(int $userId): ?string
	{
		if ($userId <= 0)
		{
			return null;
		}

		$row = self::loadUserRow($userId);
		$code = (string)($row['LANGUAGE_ID'] ?? '');

		return $code !== '' ? $code : null;
	}

	private static function loadUserRow(int $userId): ?array
	{
		if (array_key_exists($userId, self::$userRowCache))
		{
			return self::$userRowCache[$userId];
		}

		$row = UserTable::query()
			->setSelect(['NAME', 'LAST_NAME', 'TIME_ZONE', 'LANGUAGE_ID'])
			->where('ID', $userId)
			->setLimit(1)
			->fetch()
		;

		return self::$userRowCache[$userId] = is_array($row) ? $row : null;
	}

	public static function getResizedPhotoSrc(int $userId, int $width, int $height, int $cacheTtlMs = 86400): ?string
	{
		if ($userId <= 0 || $width <= 0 || $height <= 0)
		{
			return null;
		}

		$cacheId = self::getPhotoCacheId($userId, $width, $height);
		$cache = Cache::createInstance();
		if ($cache->initCache($cacheTtlMs, $cacheId, self::CACHE_DIR))
		{
			$data = $cache->getVars();
			if (is_array($data) && !empty($data['src']))
			{
				return (string)$data['src'];
			}
		}

		if (!$cache->startDataCache())
		{
			return self::loadResizedPhotoSrc($userId, $width, $height);
		}

		$src = self::loadResizedPhotoSrc($userId, $width, $height);
		if ($src === null)
		{
			$cache->abortDataCache();
		}
		else
		{
			$cache->endDataCache(['src' => $src]);
		}

		return $src;
	}

	public static function clearResizedPhotoCache(int $userId, int $width, int $height): void
	{
		if ($userId <= 0 || $width <= 0 || $height <= 0)
		{
			return;
		}

		$cacheId = self::getPhotoCacheId($userId, $width, $height);
		$cache = Cache::createInstance();
		$cache->clean($cacheId, self::CACHE_DIR);
	}

	public static function supportIsAvailable(int $userId): bool
	{
		$supportService = ServiceLocator::getInstance()->get(SupportService::class);
		if (!$supportService->isActiveSupportForUser($userId))
		{
			return false;
		}

		return true;
	}

	private static function getPhotoCacheId(int $userId, int $width, int $height): string
	{
		return "user_{$userId}_photo_{$width}x{$height}";
	}

	private static function loadResizedPhotoSrc(int $userId, int $width, int $height): ?string
	{
		$photoId = self::fetchPersonalPhotoId($userId);
		if ($photoId <= 0)
		{
			return null;
		}

		$fileTmp = \CFile::ResizeImageGet(
			$photoId,
			['width' => $width, 'height' => $height],
			BX_RESIZE_IMAGE_EXACT,
			true,
		);

		return !empty($fileTmp['src']) ? (string)$fileTmp['src'] : null;
	}

	private static function fetchPersonalPhotoId(int $userId): int
	{
		$row = UserTable::getRow([
			'select' => ['PERSONAL_PHOTO'],
			'filter' => ['=ID' => $userId],
		]);

		return (int)($row['PERSONAL_PHOTO'] ?? 0);
	}
}
