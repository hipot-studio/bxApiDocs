<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Digest;

use Bitrix\Main\Type\Date;

/**
 * Names the period pinned for a digest run in words the model and the reader both understand: the title of
 * the period and its dates in the format of the portal culture.
 *
 * The title is told only while it is true: a trimmed window, a fixed range and the last 30 days that replace
 * a period with no bounds are named by their dates alone.
 */
final class DigestPeriodText
{
	private const DATE_FORMAT = 'Y-m-d';
	private const DATES_SEPARATOR = ' — ';
	private const TITLE_SEPARATOR = ', ';

	/**
	 * @param DigestPeriod|null $period The entry the stored value stands for; null for a fixed range and a fallback.
	 * @param array{from: string, to: string}|null $bounds The pinned bounds, ISO-8601 dates; null when none is pinned.
	 * @param bool $isExact Whether the bounds are the ones the period resolves to, with no trimming.
	 */
	public static function compose(?DigestPeriod $period, ?array $bounds, bool $isExact): string
	{
		$dates = $bounds === null ? '' : self::formatBounds($bounds);
		if ($period === null || !$isExact)
		{
			return $dates;
		}

		return $dates === '' ? $period->title() : $period->title() . self::TITLE_SEPARATOR . $dates;
	}

	/**
	 * @param array{from: string, to: string} $bounds
	 */
	private static function formatBounds(array $bounds): string
	{
		return self::formatDate($bounds['from']) . self::DATES_SEPARATOR . self::formatDate($bounds['to']);
	}

	private static function formatDate(string $isoDate): string
	{
		return (new Date($isoDate, self::DATE_FORMAT))->toString();
	}
}
