<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

final class CheckInSectionUrlProvider
{
	public const SECTION_PATH = 'stafftrack/check-in/';

	private readonly string $siteDir;

	public function __construct(?string $siteDir = null)
	{
		$this->siteDir = $siteDir ?? (defined('SITE_DIR') ? (string)SITE_DIR : '/');
	}

	public function getPointUrl(int $checkInId): string
	{
		return $this->getSectionUrl() . 'point/' . $checkInId . '/';
	}

	public function getEmployeeDayUrl(int $userId, ?string $date = null): string
	{
		$url = $this->getSectionUrl() . 'employee/' . $userId . '/';

		if ($date !== null && self::isDate($date))
		{
			$url .= '?date=' . $date;
		}

		return $url;
	}

	public static function isDate(string $value): bool
	{
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches) !== 1)
		{
			return false;
		}

		return checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1]);
	}

	private function getSectionUrl(): string
	{
		return $this->siteDir . self::SECTION_PATH;
	}
}
