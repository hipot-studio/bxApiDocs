<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Dismiss\Provider\DismissProvider;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerChoice;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\SelectedBanner;
use Bitrix\Mobile\Internal\Entity\Marketing\EvaluationContext;
use Bitrix\Mobile\Internal\Entity\Marketing\RuleEvaluation;
use Bitrix\Mobile\Internal\Entity\Marketing\SelectionResult;
use Bitrix\Mobile\Internal\Entity\Marketing\Verdict;
use Bitrix\Mobile\Internal\Integration\Bitrix24\License;
use Bitrix\Mobile\Internal\Service\Marketing\Evaluator;
use Bitrix\Mobile\Internal\Service\Marketing\Manifest\ManifestCatalog;
use Bitrix\Mobile\Internal\Service\Marketing\OperatorEvaluator;
use Bitrix\Mobile\Internal\Service\Marketing\Registry;
use Bitrix\Mobile\Internal\Service\Marketing\Rule\ManifestBannerRuleSet;
use Bitrix\Mobile\Internal\Service\Marketing\Time\PortalCalendar;

/**
 * The banner of a place for a user, one at most.
 *
 * The banners of the place the registry took in are cut first without a fact: by their period and window
 * on the calendar of the portal, then by the list of dismissed elements - a refusal for the day or for good
 * hides the banner - and then, for the banners with a limit, by the showings counted over their period. The
 * list is read once while the place has a banner, the showings once and only while a banner with a limit is
 * left. The rest is judged in one evaluation, and the matched banner of the highest priority, the one read
 * last among equals, wins, provided its chosen step has a content in the language of the user. Unknown and failed
 * banners are passed over.
 *
 * Without a banner the choice names the moment the answer of the place may change by time, at most an hour on,
 * unless the evaluation failed as a whole or for a candidate: a banner a source could not judge might have
 * matched, so the choice names no moment and the place is asked again (ADR Q16, ERR-001).
 */
final class BannerSelector
{
	/** The longest an empty answer holds, in seconds. */
	public const RETRY_CEILING = 3600;

	private const SECONDS_PER_DAY = 86400;

	private ?ManifestCatalog $catalog;
	private readonly Registry $registry;
	private ?DismissProvider $dismiss;
	private readonly PortalCalendar $calendar;
	private ?License $license;
	private readonly BannerDay $day;

	/**
	 * @param (\Closure(): DateTime)|null $now the current moment; the clock of the server when not given
	 */
	public function __construct(
		?ManifestCatalog $catalog,
		Registry $registry,
		?DismissProvider $dismiss = null,
		?PortalCalendar $calendar = null,
		?License $license = null,
		?\Closure $now = null,
	)
	{
		$this->catalog = $catalog;
		$this->registry = $registry;
		$this->dismiss = $dismiss;
		$this->calendar = $calendar ?? new PortalCalendar();
		$this->license = $license;
		$this->day = new BannerDay($this->calendar, $now);
	}

	public function select(int $userId, string $placement, string $languageId): BannerChoice
	{
		$now = $this->day->now();
		$timestamp = $now->getTimestamp();

		$banners = array_values(array_filter(
			$this->getCatalog()->getBanners(),
			fn(BannerDefinition $banner): bool => BannerPlacement::matches($banner->placements, $placement)
				&& $this->isRuleOfPlacement($banner->code, $placement),
		));
		if ($banners === [])
		{
			return new BannerChoice(null, $timestamp + self::RETRY_CEILING, $timestamp);
		}

		$portalNow = $this->calendar->toCalendarTime($now);
		$dismissed = $this->getDismiss()->getDismissedState($userId);
		[$selected, $failed] = $this->choose($banners, $dismissed, $userId, $placement, $languageId, $now, $portalNow);
		if ($selected !== null)
		{
			return new BannerChoice($selected, null, $timestamp);
		}

		return new BannerChoice(
			null,
			$failed ? null : $this->retryAt($banners, $dismissed, $timestamp, $portalNow),
			$timestamp,
		);
	}

	/**
	 * @param BannerDefinition[] $banners the banners of the place
	 * @param array{codes: string[], until: array<array-key, int>, revision: int} $dismissed
	 * @return array{0: ?SelectedBanner, 1: bool} the banner, and whether the evaluation failed as a whole or
	 *     for a candidate
	 */
	private function choose(
		array $banners,
		array $dismissed,
		int $userId,
		string $placement,
		string $languageId,
		DateTime $now,
		DateTime $portalNow,
	): array
	{
		$closed = array_flip($dismissed['codes']);
		$candidates = array_values(array_filter(
			$banners,
			static fn(BannerDefinition $banner): bool => self::isScheduled($banner, $portalNow)
				&& !isset($closed[$banner->getDismissCode()]),
		));
		$candidates = $this->dropShownUpToLimit($candidates, $userId);
		if ($candidates === [])
		{
			return [null, false];
		}

		$selection = $this->evaluate($candidates, $userId, $placement, $now);
		if ($selection === null)
		{
			return [null, true];
		}

		usort(
			$candidates,
			static fn(BannerDefinition $a, BannerDefinition $b): int => [$b->priority, $b->order]
				<=> [$a->priority, $a->order],
		);

		$evaluations = $selection->getEvaluations($userId);
		foreach ($candidates as $banner)
		{
			$selected = $this->present(
				$banner,
				$evaluations[$banner->code] ?? null,
				$placement,
				$languageId,
				$now,
			);
			if ($selected !== null)
			{
				return [$selected, false];
			}
		}

		return [null, $selection->isFailed($userId)];
	}

	/**
	 * @return array{day: string, nextDayAt: int} the day of the portal and the moment its next day starts
	 */
	public function getDayInfo(): array
	{
		return $this->day->info();
	}

	/**
	 * Whether the registry took the banner in as a rule of the banner channel acting in the placement. A rule
	 * of another channel or placement under the same code turned the banner away as a duplicate, and asking
	 * the evaluation about it would fail the call for every banner of the placement.
	 */
	private function isRuleOfPlacement(string $code, string $placement): bool
	{
		$rule = $this->getRegistry()->getRule($code);

		return $rule !== null && Registry::actsIn($rule, ManifestBannerRuleSet::CHANNEL, $placement);
	}

	/**
	 * Whether the moment of the portal is in the period of the banner, its start included and its end not,
	 * and in its window. Moments of one format compare as strings.
	 */
	private static function isScheduled(BannerDefinition $banner, DateTime $portalNow): bool
	{
		$now = $portalNow->format(BannerDefinition::MOMENT_FORMAT);
		if ($banner->from !== null && $now < $banner->from)
		{
			return false;
		}

		if ($banner->to !== null && $now >= $banner->to)
		{
			return false;
		}

		return $banner->window === null || $banner->window->contains($portalNow);
	}

	/**
	 * The nearest moment the answer of the place may change by time alone, never later than the ceiling: the
	 * start of a period or of a window, the end of a refusal for the day. Every banner of the place counts,
	 * whatever its facts and showings, except one refused for good and one whose period is over. A change the
	 * time does not foretell - an action of the user, a new manifest - is left to the ceiling.
	 *
	 * @param BannerDefinition[] $banners the banners of the place
	 * @param array{codes: string[], until: array<array-key, int>, revision: int} $dismissed
	 */
	private function retryAt(array $banners, array $dismissed, int $now, DateTime $portalNow): int
	{
		$wallNow = $portalNow->format(BannerDefinition::MOMENT_FORMAT);
		$closed = array_flip($dismissed['codes']);
		$events = [];
		foreach ($banners as $banner)
		{
			$until = $dismissed['until'][$banner->getDismissCode()] ?? null;
			$isClosedForGood = $until === null && isset($closed[$banner->getDismissCode()]);
			if ($isClosedForGood || ($banner->to !== null && $banner->to <= $wallNow))
			{
				continue;
			}

			$events[] = $until;
			$events[] = $this->nextStartOf($banner, $wallNow, $portalNow);
		}

		$events = array_filter($events, static fn(?int $event): bool => $event !== null && $event > $now);
		$events[] = $now + self::RETRY_CEILING;

		return min($events);
	}

	/**
	 * The moment the banner next enters its period or its window, null when it is in both or its window
	 * opens again only after its period.
	 */
	private function nextStartOf(BannerDefinition $banner, string $wallNow, DateTime $portalNow): ?int
	{
		if ($banner->from !== null && $wallNow < $banner->from)
		{
			return $this->calendar->momentOf($banner->from);
		}

		$window = $banner->window;
		if ($window === null || $window->contains($portalNow))
		{
			return null;
		}

		$start = $window->startOn($portalNow);
		if ($start->getTimestamp() <= $portalNow->getTimestamp())
		{
			$start = $window->startOn((clone $portalNow)->add('1 day'));
		}
		$wallStart = $start->format(BannerDefinition::MOMENT_FORMAT);

		return $banner->to === null || $wallStart < $banner->to ? $this->calendar->momentOf($wallStart) : null;
	}

	/**
	 * Drops the banners whose showings over the current period reached their limit. The showings are read
	 * only when a banner with a limit is left.
	 *
	 * @param BannerDefinition[] $candidates
	 * @return BannerDefinition[]
	 */
	private function dropShownUpToLimit(array $candidates, int $userId): array
	{
		$periodKeys = [];
		foreach ($candidates as $banner)
		{
			if ($banner->limit !== null)
			{
				$periodKeys[$banner->code] = BannerImpressionStorage::periodKeyOf($banner);
			}
		}
		if ($periodKeys === [])
		{
			return $candidates;
		}

		$counts = (new BannerImpressionStorage())->getCounts($userId, $periodKeys);

		return array_values(array_filter(
			$candidates,
			static fn(BannerDefinition $banner): bool => $banner->limit === null
				|| ($counts[$banner->code] ?? 0) < $banner->limit,
		));
	}

	/**
	 * @param BannerDefinition[] $candidates
	 */
	private function evaluate(array $candidates, int $userId, string $placement, DateTime $now): ?SelectionResult
	{
		$result = (new Evaluator($this->getRegistry(), new OperatorEvaluator($this->calendar)))->evaluate(
			EvaluationContext::forUser($userId, ManifestBannerRuleSet::CHANNEL, $placement, $now),
			array_map(static fn(BannerDefinition $banner): string => $banner->code, $candidates),
		);
		$selection = $result->isSuccess() ? ($result->getData()[Evaluator::DATA_SELECTION] ?? null) : null;

		return $selection instanceof SelectionResult ? $selection : null;
	}

	/**
	 * The banner as the place shows it, null when it did not match or has nothing to say in the language.
	 */
	private function present(
		BannerDefinition $banner,
		?RuleEvaluation $evaluation,
		string $placement,
		string $languageId,
		DateTime $now,
	): ?SelectedBanner
	{
		if ($evaluation === null || $evaluation->verdict !== Verdict::Matched || $evaluation->isFailed())
		{
			return null;
		}

		$step = $banner->steps === null ? null : ($evaluation->chosen[BannerDefinition::CHOICE_STEP] ?? null);
		if ($banner->steps !== null && $step === null)
		{
			return null;
		}

		$content = $banner->contents[$step ?? BannerDefinition::COMMON_CONTENT] ?? null;
		$fields = $content?->localized($languageId);
		if ($fields === null)
		{
			return null;
		}

		$stepIndex = $step === null || $banner->steps === null
			? false
			: array_search($step, array_keys($banner->steps->alternatives), true);

		return new SelectedBanner(
			$banner->code,
			$placement,
			$content->kind,
			$fields,
			$content->action,
			$banner->dismissMode->value,
			$banner->getDismissCode(),
			$banner->limit !== null,
			$banner->analytics + [
				'step' => $stepIndex === false ? null : $stepIndex + 1,
				'day' => $this->getPortalDay($now),
			],
			$this->day->dayOf($now),
			$this->day->nextDayAt($now),
		);
	}

	/**
	 * Calendar days of the portal from the day of its creation to today, null when the creation is unknown.
	 */
	private function getPortalDay(DateTime $now): ?int
	{
		$createdAt = $this->getLicense()->getCreatedAt();
		if ($createdAt === null)
		{
			return null;
		}

		$created = $this->calendar->toCalendarTime($createdAt)->setTime(0, 0, 0);
		$today = $this->calendar->toCalendarTime($now)->setTime(0, 0, 0);

		return (int)round(($today->getTimestamp() - $created->getTimestamp()) / self::SECONDS_PER_DAY);
	}

	private function getCatalog(): ManifestCatalog
	{
		return $this->catalog ??= ManifestCatalog::fromConfiguration();
	}

	private function getRegistry(): Registry
	{
		return $this->registry;
	}

	private function getDismiss(): DismissProvider
	{
		return $this->dismiss ??= ServiceLocator::getInstance()->get(DismissProvider::class);
	}

	private function getLicense(): License
	{
		return $this->license ??= new License();
	}
}
