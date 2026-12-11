<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Integration\Main\UserOptionReader;

/**
 * The showings of the banners with a limit, counted per user over the period of each banner, in one option
 * row: {version: 2, banners: {code: {from, count, ids}}}. A count belongs to the start of the period it was
 * made in, so a new start counts anew while a new end or limit keeps it, as does a banner missing from the
 * catalog for a while. The last IDs of the showings keep
 * a repeated report from counting twice. The daily form of the former version holds nothing for a period
 * and is replaced on the next write.
 */
final class BannerImpressionStorage
{
	public const OPTION_NAME = 'marketing_banner_impressions';
	public const MAX_IDS = 20;

	private const VERSION = 2;
	private const LOCK_TIMEOUT = 10;

	/**
	 * The key of the period the showings of the banner are counted in: its start, '' for a banner shown
	 * since ever.
	 */
	public static function periodKeyOf(BannerDefinition $banner): string
	{
		return $banner->from ?? '';
	}

	/**
	 * @param array<string, string> $periodKeys code => the key of its current period
	 * @return array<string, int> code => the showings counted in that period
	 */
	public function getCounts(int $userId, array $periodKeys): array
	{
		$entries = $this->read($userId);
		$counts = [];
		foreach ($periodKeys as $code => $periodKey)
		{
			$entry = $entries[$code] ?? null;
			$counts[$code] = $entry !== null && $entry['from'] === $periodKey ? $entry['count'] : 0;
		}

		return $counts;
	}

	/**
	 * Counts a showing unless its ID is already counted or the count reached the limit; then nothing is
	 * written. A showing without an ID always counts. The codes of $catalogKeys whose period ended or is
	 * counted for another start are dropped with the write; a code missing from them is kept, since its
	 * banner may be missing from this catalog only for a while.
	 *
	 * @param array<string, ?string> $catalogKeys code => the key of the current period of every banner of
	 *     the catalog, null for a period that ended
	 * @throws \RuntimeException when the row is not locked or not written
	 */
	public function record(
		int $userId,
		string $code,
		string $periodKey,
		int $limit,
		?string $impressionId,
		array $catalogKeys,
	): void
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$lock = 'mobile:banner-impressions:' . $userId;
		if (!$connection->lock($lock, self::LOCK_TIMEOUT))
		{
			throw new \RuntimeException('Could not lock banner impressions.');
		}

		$pool->useMasterOnly(true);
		try
		{
			$entries = array_filter(
				$this->read($userId),
				static fn(array $entry, string $entryCode): bool => !array_key_exists($entryCode, $catalogKeys)
					|| $catalogKeys[$entryCode] === $entry['from'],
				ARRAY_FILTER_USE_BOTH,
			);
			$entry = ($entries[$code]['from'] ?? null) === $periodKey
				? $entries[$code]
				: ['from' => $periodKey, 'count' => 0, 'ids' => []]
			;
			$isCounted = $impressionId !== null && in_array($impressionId, $entry['ids'], true);
			if ($isCounted || $entry['count'] >= $limit)
			{
				return;
			}

			$entry['count']++;
			if ($impressionId !== null)
			{
				$entry['ids'] = array_slice([...$entry['ids'], $impressionId], -self::MAX_IDS);
			}
			$entries[$code] = $entry;

			$state = ['version' => self::VERSION, 'banners' => $entries];
			if (!\CUserOptions::SetOption('mobile', self::OPTION_NAME, $state, false, $userId))
			{
				throw new \RuntimeException('Could not save banner impressions.');
			}
		}
		finally
		{
			try
			{
				$connection->unlock($lock);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
	}

	/**
	 * @return array<string, array{from: string, count: int, ids: string[]}> the well-formed entries of the row
	 */
	private function read(int $userId): array
	{
		$raw = UserOptionReader::read([$userId], 'mobile', self::OPTION_NAME)[$userId] ?? null;
		$state = $raw === null ? null : unserialize($raw, ['allowed_classes' => false]);
		if (!is_array($state) || ($state['version'] ?? null) !== self::VERSION || !is_array($state['banners'] ?? null))
		{
			return [];
		}

		$entries = [];
		foreach ($state['banners'] as $code => $entry)
		{
			if (!is_string($code) || !is_array($entry))
			{
				continue;
			}

			$from = $entry['from'] ?? null;
			$count = $entry['count'] ?? null;
			$ids = $entry['ids'] ?? null;
			if (is_string($from) && is_int($count) && is_array($ids))
			{
				$entries[$code] = [
					'from' => $from,
					'count' => $count,
					'ids' => array_values(array_filter($ids, 'is_string')),
				];
			}
		}

		return $entries;
	}
}
