<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Config;

use Bitrix\Main\Type\DateTime;

/**
 * Settings of one survey version.
 *
 * The configuration is edited outside the code, so a key it does not carry is read as "do not
 * show": no status keeps the survey off, an empty region or locale list allows nobody, and the
 * sample is empty until a percent is set. Only the frequency limits have working defaults, because
 * a missing limit there would mean "show without any limit".
 */
final class SurveyVersion
{
	public const STATUS_ACTIVE = 'active';

	private const DEFAULT_MIN_SUCCESS_RUNS = 5;
	private const DEFAULT_MAX_ATTEMPTS = 2;
	private const DEFAULT_POSTPONE_DAYS = 7;
	private const DEFAULT_IGNORED_DAYS = 30;

	/**
	 * @param list<string> $allowedRegions
	 * @param list<string> $locales
	 */
	public function __construct(
		public readonly string $code,
		public readonly int $version,
		public readonly string $status,
		public readonly array $allowedRegions,
		public readonly int $samplePercent,
		public readonly int $minSuccessRuns,
		public readonly int $maxAttempts,
		public readonly int $postponeDays,
		public readonly int $ignoredDays,
		public readonly ?DateTime $activeFrom,
		public readonly ?DateTime $activeTo,
		public readonly array $locales,
	)
	{
	}

	/**
	 * @param array<string, mixed> $config
	 */
	public static function fromConfig(array $config): ?self
	{
		$code = is_string($config['code'] ?? null) ? trim($config['code']) : '';
		$version = self::toInt($config['version'] ?? null, 0);

		if ($code === '' || $version <= 0 || !self::isKeyPartAcceptable($code))
		{
			return null;
		}

		return new self(
			$code,
			$version,
			is_string($config['status'] ?? null) ? trim($config['status']) : '',
			self::toStringList($config['allowed_regions'] ?? null),
			min(100, self::toInt($config['sample_percent'] ?? null, 0)),
			self::toInt($config['min_success_runs'] ?? null, self::DEFAULT_MIN_SUCCESS_RUNS),
			self::toInt($config['max_attempts'] ?? null, self::DEFAULT_MAX_ATTEMPTS),
			self::toInt($config['postpone_days'] ?? null, self::DEFAULT_POSTPONE_DAYS),
			self::toInt($config['ignored_days'] ?? null, self::DEFAULT_IGNORED_DAYS),
			self::toMoment($config['active_from'] ?? null),
			self::toMoment($config['active_to'] ?? null),
			self::toStringList($config['locales'] ?? null),
		);
	}

	public function isActiveAt(DateTime $moment): bool
	{
		if ($this->status !== self::STATUS_ACTIVE)
		{
			return false;
		}

		if ($this->activeFrom !== null && $moment->getTimestamp() < $this->activeFrom->getTimestamp())
		{
			return false;
		}

		return $this->activeTo === null || $moment->getTimestamp() <= $this->activeTo->getTimestamp();
	}

	public function allowsRegion(string $region): bool
	{
		return in_array(mb_strtolower($region), $this->allowedRegions, true);
	}

	public function allowsLocale(string $locale): bool
	{
		return in_array(mb_strtolower($locale), $this->locales, true);
	}

	/**
	 * The code of the survey is the only part of the idempotency key of C7 that comes from the
	 * configuration of the portal, and the receiver answers 422 to a key part carrying a colon or a
	 * control character. The other parts are safe by construction: the identifier of the form is a
	 * UUID v4, the version is an integer and the key of the user is hex.
	 *
	 * A code the receiver would refuse is read the way every other invalid configuration is read -
	 * as no version at all - so a mistake in the option keeps the survey off instead of collecting
	 * answers nobody can deliver.
	 */
	private static function isKeyPartAcceptable(string $value): bool
	{
		return preg_match('/[\x00-\x1F\x7F:]/', $value) === 0;
	}

	private static function toInt(mixed $value, int $default): int
	{
		if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1))
		{
			return $default;
		}

		return max(0, (int)$value);
	}

	/**
	 * @return list<string>
	 */
	private static function toStringList(mixed $value): array
	{
		if (!is_array($value))
		{
			return [];
		}

		$result = [];
		foreach ($value as $item)
		{
			if (is_string($item) && trim($item) !== '')
			{
				$result[] = mb_strtolower(trim($item));
			}
		}

		return array_values(array_unique($result));
	}

	private static function toMoment(mixed $value): ?DateTime
	{
		if (!is_string($value) || trim($value) === '')
		{
			return null;
		}

		$timestamp = strtotime($value);

		return $timestamp === false ? null : DateTime::createFromTimestamp($timestamp);
	}
}
