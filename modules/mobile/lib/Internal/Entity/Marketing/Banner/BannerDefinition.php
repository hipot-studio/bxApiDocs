<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Entity\Marketing\Banner;

use Bitrix\Mobile\Internal\Entity\Marketing\Choice;
use Bitrix\Mobile\Internal\Entity\Marketing\ConditionGroup;
use Bitrix\Mobile\Internal\Service\Marketing\Time\TimeWindow;

/**
 * A banner as a manifest describes it: where it shows, how it ranks among the banners of a place, when
 * it may show and how many times over its period, how long a refusal holds, whom it is for and, optionally,
 * the steps it walks the user through, each with its own content.
 */
final readonly class BannerDefinition
{
	public const CHOICE_STEP = 'step';

	/** A bound of the period: the wall time of the portal, without seconds or zone. */
	public const MOMENT_FORMAT = 'Y-m-d\TH:i';

	/** The key of the content shared by a banner without steps. */
	public const COMMON_CONTENT = '';

	private const DISMISS_PREFIX = 'banner-';

	/**
	 * @param string[] $placements
	 * @param string|null $from the moment of the portal the banner starts to show at, inclusive, self::MOMENT_FORMAT
	 * @param string|null $to the moment of the portal the banner stops showing at, exclusive, self::MOMENT_FORMAT
	 * @param int|null $limit the showings to a user over the period; null when they are neither counted nor limited
	 * @param array<string, BannerContent> $contents step code, or self::COMMON_CONTENT => content
	 * @param array{tool: string, category: string, section: string} $analytics
	 * @param string $source the path of the manifest the banner comes from
	 * @param int $order the place of the banner among all banners of the configured manifests
	 */
	public function __construct(
		public string $code,
		public array $placements,
		public int $priority,
		public ?string $from,
		public ?string $to,
		public ?TimeWindow $window,
		public ?int $limit,
		public BannerDismissMode $dismissMode,
		public ConditionGroup $audience,
		public ?Choice $steps,
		public array $contents,
		public array $analytics,
		public string $source,
		public int $order,
	)
	{
	}

	/**
	 * The code of the banner in the list of dismissed elements. Segments of a banner code hold neither
	 * "_" nor "-", so no two banners share one.
	 */
	public static function dismissCodeOf(string $code): string
	{
		return self::DISMISS_PREFIX . str_replace('.', '_', $code);
	}

	public function getDismissCode(): string
	{
		return self::dismissCodeOf($this->code);
	}
}
