<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im\Blocks;

use Bitrix\Main\SiteTable;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Provider\CheckInSectionUrlProvider;

final readonly class CheckInMapAction
{
	public const BLOCK_ID = 'checkInMap';

	private function __construct(
		public int $checkInId,
		public int $userId,
	)
	{
	}

	public static function fromCheckIn(CheckInDto $dto): ?self
	{
		if ($dto->id <= 0 || !self::hasPoint($dto))
		{
			return null;
		}

		return new self($dto->id, $dto->userId);
	}

	public static function hasPoint(CheckInDto $dto): bool
	{
		return $dto->userId > 0 && !($dto->latitude === 0.0 && $dto->longitude === 0.0);
	}

	public function getUrl(): string
	{
		return (new CheckInSectionUrlProvider())->getPointUrl($this->checkInId);
	}

	public static function matchesUrl(string $url, int $checkInId): bool
	{
		$parts = parse_url($url);
		if (
			!is_array($parts)
			|| $checkInId <= 0
			|| array_diff_key($parts, ['path' => true]) !== []
		)
		{
			return false;
		}

		$path = (string)($parts['path'] ?? '');
		$pointPath = CheckInSectionUrlProvider::SECTION_PATH . 'point/' . $checkInId . '/';
		if (!str_ends_with($path, $pointPath))
		{
			return false;
		}

		$siteDir = substr($path, 0, -strlen($pointPath));

		return $siteDir === '/' || self::isSiteDir($siteDir);
	}

	private static function isSiteDir(string $dir): bool
	{
		$site = SiteTable::getRow([
			'select' => ['LID'],
			'filter' => ['=DIR' => $dir],
			'cache' => ['ttl' => 86400],
		]);

		return $site !== null;
	}
}
