<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Provider\Marketing;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Composition\Marketing\DefaultRegistryFactory;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\SelectedBanner;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\BannerDay;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\BannerSelector;
use Bitrix\Mobile\Internal\Service\Marketing\Manifest\BannerParser;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;
use Bitrix\Mobile\Public\Features\BannerSlotFeature;

/**
 * The banner of a place for a user, in the form the client reads (C1):
 * {banner: {code, placement, kind, content, action, dismiss, dismissCode, countShows, analytics} | null, day,
 * nextDayAt, now, retryAt?}. The placement is the one asked for, even when the banner names a common place such as "crm.list";
 * dismiss is the reaction of the banner to a refusal, day or forever. The limit of the showings and their count
 * stay on the server: it alone decides whether the banner shows.
 *
 * now is the moment the answer and its day are of; retryAt, in an empty answer only, is the moment the answer
 * may change by time, at most an hour after now, and the client does not ask about the place before it. Both
 * are Unix seconds.
 *
 * A place that is not a code, a selection that fails and switched off placement banners all give no banner
 * and never an error: the list the banner stands in works the same without it. A failed selection names no
 * retryAt, so the next opening asks again; a place that is not a code and switched off banners retry in an
 * hour. While the banners are switched off nothing is read - no manifest, no fact, no state of the day.
 *
 * @phpstan-type BannerPayload array{
 *     code: string,
 *     placement: string,
 *     kind: string,
 *     content: array<string, string>,
 *     action: string|array{type: string, url: string},
 *     dismiss: 'day'|'forever',
 *     dismissCode: string,
 *     countShows: bool,
 *     analytics: array{tool: string, category: string, section: string, step: ?int, day: ?int},
 * }
 * @phpstan-type BannerAnswer array{banner: BannerPayload|null, day: string, nextDayAt: int, now: int, retryAt?: int}
 */
final class BannerProvider
{
	private ?BannerSelector $selector;
	private ?BannerDay $day;
	private ?SelectionLog $log;

	public function __construct(?BannerSelector $selector = null, ?BannerDay $day = null, ?SelectionLog $log = null)
	{
		$this->selector = $selector;
		$this->day = $day;
		$this->log = $log;
	}

	/**
	 * @return BannerAnswer
	 */
	public function getForPlacement(int $userId, string $placement, string $languageId): array
	{
		if (!$this->maySelect($userId, $placement))
		{
			$now = $this->getDay()->now()->getTimestamp();

			return $this->emptyAnswer($now, $now + BannerSelector::RETRY_CEILING);
		}

		try
		{
			$choice = $this->getSelector()->select($userId, $placement, $languageId);
		}
		catch (\Throwable $throwable)
		{
			$this->getLog()->write(
				'Marketing banners: the banner of "' . $placement . '" is not selected - '
				. SelectionLog::describe($throwable),
			);

			return $this->emptyAnswer($this->getDay()->now()->getTimestamp(), null);
		}

		$selected = $choice->banner;
		if ($selected === null)
		{
			return $this->emptyAnswer($choice->now, $choice->retryAt);
		}

		return [
			'banner' => self::toArray($selected),
			'day' => $selected->day,
			'nextDayAt' => $selected->nextDayAt,
			'now' => $choice->now,
		];
	}

	/**
	 * @return BannerAnswer
	 */
	private function emptyAnswer(int $now, ?int $retryAt): array
	{
		$answer = ['banner' => null] + $this->getDay()->info(DateTime::createFromTimestamp($now)) + ['now' => $now];

		return $retryAt === null ? $answer : $answer + ['retryAt' => $retryAt];
	}

	private function maySelect(int $userId, string $placement): bool
	{
		return $userId > 0
			&& preg_match(BannerParser::PLACEMENT_PATTERN, $placement) === 1
			&& Feature::isEnabled(BannerSlotFeature::class)
		;
	}

	/**
	 * @return BannerPayload
	 */
	private static function toArray(SelectedBanner $banner): array
	{
		return [
			'code' => $banner->code,
			'placement' => $banner->placement,
			'kind' => $banner->kind,
			'content' => $banner->content,
			'action' => $banner->action,
			'dismiss' => $banner->dismiss,
			'dismissCode' => $banner->dismissCode,
			'countShows' => $banner->countShows,
			'analytics' => $banner->analytics,
		];
	}

	private function getSelector(): BannerSelector
	{
		return $this->selector ??= new BannerSelector(null, (new DefaultRegistryFactory())->createDefault());
	}

	private function getDay(): BannerDay
	{
		return $this->day ??= new BannerDay();
	}

	private function getLog(): SelectionLog
	{
		return $this->log ??= new SelectionLog();
	}
}
