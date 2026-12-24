<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;

/**
 * Classifies the portal and a user as "old" or "new" audience relative to the
 * BitrixGPT Agent rollout cutoff date. Reused by the launch banner targeting
 * and the welcome-message pipeline; published as a trigger-automation domain
 * contract (the CRM team is a prospective consumer).
 */
class AudienceClassifierService
{
	private const MODULE = 'aiassistant';
	private const OPTION_CUTOFF_DATE = 'launch_banner_cutoff_date';

	private const PRESET_CRM = 'crm';

	// The registration date never changes for a user, so its point-select is
	// cached cross-hit (the classifier runs on every widget render, which lives
	// in the global footer). Immutable fact => no invalidation, only a long TTL.
	private const REGISTER_CACHE_TTL = 86400;
	private const REGISTER_CACHE_DIR = '/aiassistant/audience-register';

	/**
	 * Per-request memoization of the classification inputs: one classification
	 * involves several predicate calls sharing the same facts, and the service
	 * itself runs both in page render and in the background job of the same hit.
	 * Keyed by fact name (user register time - by user id); null is a valid
	 * cached value, hence array_key_exists over isset.
	 *
	 * @var array<string, int|string|null>
	 */
	private array $memo = [];

	/**
	 * The classification is valid only when every input fact is known: a parseable
	 * cutoff option, the portal creation time and the user registration date.
	 * When invalid, both isOldAudience() and isNewAudience() return false, so
	 * neither the banner targeting nor the welcome branch activates (fail-safe).
	 */
	public function hasValidClassification(int $userId): bool
	{
		return $this->cutoffTime() !== null
			&& $this->portalCreateTime() !== null
			&& $this->userRegisterTime($userId) !== null;
	}

	/**
	 * Cheap prerequisite check: a missing or unparseable cutoff option makes any
	 * classification invalid, so callers may exit early without paying for the
	 * portal and user fact queries.
	 */
	public function isCutoffConfigured(): bool
	{
		return $this->cutoffTime() !== null;
	}

	public function isOldPortal(): bool
	{
		$cutoffTime = $this->cutoffTime();
		$portalCreateTime = $this->portalCreateTime();

		if ($cutoffTime === null || $portalCreateTime === null)
		{
			return false;
		}

		return $portalCreateTime < $cutoffTime;
	}

	public function isNewPortal(): bool
	{
		$cutoffTime = $this->cutoffTime();
		$portalCreateTime = $this->portalCreateTime();

		if ($cutoffTime === null || $portalCreateTime === null)
		{
			return false;
		}

		return $portalCreateTime >= $cutoffTime;
	}

	public function isOldUser(int $userId): bool
	{
		$cutoffTime = $this->cutoffTime();
		$userRegisterTime = $this->userRegisterTime($userId);

		if ($cutoffTime === null || $userRegisterTime === null)
		{
			return false;
		}

		return $userRegisterTime < $cutoffTime;
	}

	public function isOldAudience(int $userId): bool
	{
		return $this->hasValidClassification($userId)
			&& $this->isOldPortal()
			&& $this->isOldUser($userId);
	}

	public function isNewAudience(int $userId): bool
	{
		return $this->hasValidClassification($userId) && !$this->isOldAudience($userId);
	}

	public function isCrmRegistrationTarget(): bool
	{
		$presetId = $this->portalPresetId();

		return $presetId === self::PRESET_CRM
			|| str_starts_with($presetId, self::PRESET_CRM . '_');
	}

	private function cutoffTime(): ?int
	{
		if (!array_key_exists('cutoff', $this->memo))
		{
			$this->memo['cutoff'] = $this->getCutoffTime();
		}

		return $this->memo['cutoff'];
	}

	private function portalCreateTime(): ?int
	{
		if (!array_key_exists('portalCreate', $this->memo))
		{
			$this->memo['portalCreate'] = $this->getPortalCreateTime();
		}

		return $this->memo['portalCreate'];
	}

	private function userRegisterTime(int $userId): ?int
	{
		$key = "userRegister:{$userId}";
		if (!array_key_exists($key, $this->memo))
		{
			$this->memo[$key] = $this->getUserRegisterTime($userId);
		}

		return $this->memo[$key];
	}

	private function portalPresetId(): string
	{
		if (!array_key_exists('preset', $this->memo))
		{
			$this->memo['preset'] = $this->getPortalPresetId();
		}

		return $this->memo['preset'];
	}

	protected function getCutoffTime(): ?int
	{
		$cutoffRaw = (string)Option::get(self::MODULE, self::OPTION_CUTOFF_DATE, '');
		if ($cutoffRaw === '')
		{
			return null;
		}

		$cutoffTime = strtotime($cutoffRaw);

		return $cutoffTime === false ? null : $cutoffTime;
	}

	protected function getPortalCreateTime(): ?int
	{
		if (!Loader::includeModule('bitrix24') || !class_exists(\CBitrix24::class))
		{
			return null;
		}

		$time = (int)\CBitrix24::getCreateTime();

		return $time > 0 ? $time : null;
	}

	protected function getUserRegisterTime(int $userId): ?int
	{
		if ($userId <= 0)
		{
			return null;
		}

		$cache = Cache::createInstance();
		$cacheId = self::MODULE . '_user_register_ts_' . $userId;
		if ($cache->initCache(self::REGISTER_CACHE_TTL, $cacheId, self::REGISTER_CACHE_DIR))
		{
			$cached = $cache->getVars();

			return is_int($cached['ts'] ?? null) ? $cached['ts'] : null;
		}

		$registerTime = $this->queryUserRegisterTime($userId);

		// Only a resolved timestamp is cached: a missing user/date is a rare edge
		// that may still resolve later, so it is re-queried instead of being
		// pinned as null for the whole TTL.
		if ($registerTime !== null && $cache->startDataCache())
		{
			$cache->endDataCache(['ts' => $registerTime]);
		}

		return $registerTime;
	}

	protected function queryUserRegisterTime(int $userId): ?int
	{
		$row = UserTable::query()
			->setSelect(['DATE_REGISTER'])
			->where('ID', '=', $userId)
			->fetch();

		if (empty($row['DATE_REGISTER']) || !($row['DATE_REGISTER'] instanceof \Bitrix\Main\Type\DateTime))
		{
			return null;
		}

		return $row['DATE_REGISTER']->getTimestamp();
	}

	protected function getPortalPresetId(): string
	{
		$siteId = defined('SITE_ID') ? SITE_ID : false;

		return (string)Option::get('bitrix24', 'preset:id', '', $siteId);
	}
}
