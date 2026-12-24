<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\Config\Feature\SyncConflictVersionFlag;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Version;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Type\DateTime;

/**
 * Decides whether a sync conflict may be settled by a new version instead of a conflict copy:
 * the overwritten version must survive the write in the history of the file.
 */
class SyncConflictVersionPolicy
{
	public const MIN_KEEP_DAYS = 7;
	public const MIN_VERSION_LIMIT = 3;

	public function isEnabled(): bool
	{
		return Feature::isEnabled(SyncConflictVersionFlag::class);
	}

	public function canKeepOverwrittenVersion(Version $head): bool
	{
		return $this->isEnabled()
			&& $this->isHeadKeptLongEnough($head)
			&& $this->isVersionLimitEnough()
		;
	}

	private function isHeadKeptLongEnough(Version $head): bool
	{
		$ttl = $this->getHistoryTtlDays();
		if ($ttl < 0)
		{
			return true;
		}
		if ($ttl === 0)
		{
			return false;
		}

		$createTime = $head->getCreateTime();
		if (!$createTime instanceof DateTime)
		{
			return false;
		}

		$expiresAt = clone $createTime;
		$expiresAt->add($ttl . ' days');

		$threshold = new DateTime();
		$threshold->add(self::MIN_KEEP_DAYS . ' days');

		return $expiresAt->getTimestamp() >= $threshold->getTimestamp();
	}

	private function isVersionLimitEnough(): bool
	{
		$limit = $this->getVersionLimit();

		return $limit === 0 || $limit >= self::MIN_VERSION_LIMIT;
	}

	/** Days to keep a version of a file: -1 is unlimited, 0 is no history. */
	protected function getHistoryTtlDays(): int
	{
		return Configuration::getFileVersionTtl();
	}

	/** Maximum count of versions per file, 0 is unlimited. */
	protected function getVersionLimit(): int
	{
		return (int)Configuration::getVersionLimitPerFile();
	}
}
