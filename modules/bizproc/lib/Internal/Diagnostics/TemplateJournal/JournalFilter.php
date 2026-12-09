<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

use Bitrix\Main\Type\DateTime;

/**
 * Normalized filter of the template journal: every value arriving from a request is bounded here, so the
 * reader and the cache key see the same selection.
 */
final class JournalFilter
{
	public const DEFAULT_DAYS = 7;
	public const MAX_DAYS = 30;

	private const ACTIVITY_PREFIXES = ['name:', 'type:'];

	private const DAY_SECONDS = 86400;

	/**
	 * @param int[] $types
	 */
	private function __construct(
		public readonly int $templateId,
		public readonly DateTime $from,
		public readonly DateTime $to,
		public readonly array $types,
		public readonly ?string $activity,
		public readonly bool $periodClamped,
	)
	{
	}

	/**
	 * @param array $types record types as they came, {@see \CBPTrackingType}
	 * @param string|null $activity `name:<activity name>` or `type:<activity type>`
	 */
	public static function create(
		int $templateId,
		?DateTime $from,
		?DateTime $to,
		array $types,
		?string $activity,
		DateTime $now,
	): self
	{
		$toTimestamp = ($to ?? $now)->getTimestamp();
		$fromTimestamp = $from?->getTimestamp() ?? $toTimestamp - self::DEFAULT_DAYS * self::DAY_SECONDS;

		if ($fromTimestamp > $toTimestamp)
		{
			[$fromTimestamp, $toTimestamp] = [$toTimestamp, $fromTimestamp];
		}

		$earliestFrom = self::earliestFrom($toTimestamp);
		$periodClamped = $fromTimestamp < $earliestFrom;
		if ($periodClamped)
		{
			$todayEnd = (clone $now)->setTime(23, 59, 59)->getTimestamp();
			if ($fromTimestamp <= $todayEnd && $toTimestamp > $todayEnd)
			{
				$toTimestamp = $todayEnd;
			}

			$fromTimestamp = max($fromTimestamp, self::earliestFrom($toTimestamp));
		}

		return new self(
			$templateId,
			DateTime::createFromTimestamp($fromTimestamp),
			DateTime::createFromTimestamp($toTimestamp),
			self::normalizeTypes($types),
			self::normalizeActivity($activity),
			$periodClamped,
		);
	}

	public function cacheKey(): string
	{
		return md5(json_encode([
			'templateId' => $this->templateId,
			'from' => $this->from->getTimestamp(),
			'to' => $this->to->getTimestamp(),
			'types' => $this->types,
			'activity' => $this->activity,
		], JSON_THROW_ON_ERROR));
	}

	/**
	 * The period is bounded in calendar days: the day it ends and MAX_DAYS whole days before it, as the presets
	 * of the filter for 30 days and for a month of 31 days count them.
	 */
	private static function earliestFrom(int $toTimestamp): int
	{
		return DateTime::createFromTimestamp($toTimestamp)
			->setTime(0, 0)
			->add('-' . self::MAX_DAYS . ' days')
			->getTimestamp()
		;
	}

	/**
	 * @return int[]
	 */
	private static function normalizeTypes(array $types): array
	{
		$allowed = array_diff(
			(new \ReflectionClass(\CBPTrackingType::class))->getConstants(),
			\CBPTrackingService::DEBUG_TRACK_TYPES,
		);

		$normalized = [];
		foreach ($types as $type)
		{
			if (is_string($type) && preg_match('/^[0-9]+$/D', $type) === 1)
			{
				$type = (int)$type;
			}

			if (is_int($type) && in_array($type, $allowed, true))
			{
				$normalized[$type] = $type;
			}
		}

		if (empty($normalized))
		{
			return [\CBPTrackingType::Error];
		}

		sort($normalized);

		return $normalized;
	}

	private static function normalizeActivity(?string $activity): ?string
	{
		if ($activity === null)
		{
			return null;
		}

		foreach (self::ACTIVITY_PREFIXES as $prefix)
		{
			if (str_starts_with($activity, $prefix) && strlen($activity) > strlen($prefix))
			{
				return $activity;
			}
		}

		return null;
	}
}
