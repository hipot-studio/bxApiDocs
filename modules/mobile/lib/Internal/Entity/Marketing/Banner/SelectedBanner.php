<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Entity\Marketing\Banner;

/**
 * The banner a place shows a user now: the content of its chosen step in the language of the user, how a
 * refusal of it is kept, whether its showings are counted, what its analytics report, and the day of the
 * portal the choice holds for.
 */
final readonly class SelectedBanner
{
	/**
	 * @param string $kind BannerContent::KIND_*
	 * @param array<string, string> $content the fields of the content in the language of the user
	 * @param string|array{type: string, url: string} $action a known action or an external link
	 * @param 'day'|'forever' $dismiss BannerDismissMode value
	 * @param bool $countShows whether the showings are counted against a limit, so the client reports them
	 * @param array{tool: string, category: string, section: string, step: ?int, day: ?int} $analytics step - the
	 *     number of the chosen step from 1, null for a banner without steps; day - calendar days of the portal
	 *     since its creation, null when the creation is unknown
	 * @param string $day the day of the portal, Y-m-d
	 * @param int $nextDayAt the moment the next day of the portal starts, a Unix timestamp
	 */
	public function __construct(
		public string $code,
		public string $placement,
		public string $kind,
		public array $content,
		public string|array $action,
		public string $dismiss,
		public string $dismissCode,
		public bool $countShows,
		public array $analytics,
		public string $day,
		public int $nextDayAt,
	)
	{
	}
}
