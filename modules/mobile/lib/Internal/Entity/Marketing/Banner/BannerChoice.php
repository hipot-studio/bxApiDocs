<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Entity\Marketing\Banner;

/**
 * What a place shows a user now: the banner, or none and the moment the answer of the place may change
 * by time alone.
 */
final readonly class BannerChoice
{
	/**
	 * @param int|null $retryAt Unix seconds, later than $now; only without a banner, and not when the evaluation
	 *     failed: a banner it could not judge might have matched
	 * @param int $now the moment of the choice, Unix seconds
	 */
	public function __construct(
		public ?SelectedBanner $banner,
		public ?int $retryAt,
		public int $now,
	)
	{
	}
}
