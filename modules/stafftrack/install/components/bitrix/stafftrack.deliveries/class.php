<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityCompletionUnavailable;
use Bitrix\StaffTrack\Internal\Integration\UI\DeliveriesGrid\DayGrid;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterCriteria;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterDescription;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterPresetSynchronizer;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterSpec;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Public\Provider\Delivery\DayProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\DeliveriesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\OnboardingProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitSlotProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ZoneProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesMapProvider;
use Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter;

Loc::loadMessages(__FILE__);

class StaffTrackDeliveriesComponent extends \CBitrixComponent
{
	// The search and the filter of the section in the toolbar of the page: the drivers picked fall into the search
	// as chips
	private const FILTER_ID = FilterDescription::FILTER_ID;
	// The places of the page header the section draws its controls into
	private const TOOLBAR_IDS = [
		'actionId' => 'stafftrack-deliveries-toolbar-action',
		'filterHostId' => 'stafftrack-deliveries-toolbar-filter',
		'zoneSearchId' => 'stafftrack-deliveries-toolbar-zone-search',
		'dateId' => 'stafftrack-deliveries-toolbar-date',
		'viewsId' => 'stafftrack-deliveries-toolbar-views',
		'countersId' => 'stafftrack-deliveries-toolbar-counters',
	];
	// The grid of the view «List» waits in this hidden place until the section moves it into the view
	private const LIST_SOURCE_ID = 'stafftrack-deliveries-list-source';
	// The menu of the page above its title; the section knows its ID, its tabs and the event of its tabs
	private const MENU_ID = 'stafftrack-deliveries-menu';
	private const OPEN_MODE_EVENT = 'StaffTrack.Deliveries:openMode';
	// The marshmallow of the portal in the stub of the grid: at a laptop while the deliveries are to come from the
	// deals, puzzled when the drivers picked have none, as the panel of the map shows them
	private const LIST_EMPTY_POSE = 'mascot-sitting-laptop-front';
	private const LIST_NOTHING_POSE = 'mascot-standing-puzzled';
	private const LIST_MASCOT_SIZE = 140;

	// The number «Without a driver» for the tab of the deliveries
	private int $menuCounterValue = 0;

	public function executeComponent(): void
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return;
		}

		$this->arResult = $this->prepareResult();

		$this->includeComponentTemplate();
	}

	protected function prepareResult(): array
	{
		$userId = $this->getCurrentUserId();
		if (!$this->getAvailabilityProvider()->isAvailable($userId))
		{
			return [
				'IS_AVAILABLE' => false,
			];
		}

		// The opening makes the user a recipient of the number at the item of the menu of the portal; the reload of
		// the grid of the page only shows it
		$this->menuCounterValue = $this->isListRequest()
			? $this->menuCounter()->value($userId)
			: $this->menuCounter()->showTo($userId)
		;

		$pageTitles = [
			'runs' => Loc::getMessage('STAFFTRACK_DELIVERIES_PAGE_TITLE'),
			'zones' => Loc::getMessage('STAFFTRACK_DELIVERIES_MENU_ZONES'),
		];
		$result = [
			'IS_AVAILABLE' => true,
			'PAGE_TITLE' => $pageTitles[$this->isZonesMode() && !$this->isSliderFrame() ? 'zones' : 'runs'],
		];

		$mapProvider = $this->getMapProvider();
		if (!$mapProvider->isMapAvailable())
		{
			return $result + [
				'IS_MAP_AVAILABLE' => false,
				'STUB_TITLE' => Loc::getMessage('STAFFTRACK_DELIVERIES_STUB_TITLE'),
				'STUB_DESC' => Loc::getMessage('STAFFTRACK_DELIVERIES_STUB_DESC'),
				'ONBOARDING' => $this->getOnboardingProvider()->get(false)->toArray(),
			];
		}

		$utcOffset = $this->getUserUtcOffset();
		$today = $this->getUserToday($utcOffset);
		$toolbar = $this->prepareToolbar();
		$routingMode = $this->getRoutingModeProvider()->mode();

		return $result + [
			'IS_MAP_AVAILABLE' => true,
			'TOOLBAR' => $toolbar,
			// The grid of the portal needs the page header: a slider frame keeps the list of the section itself
			'LIST' => $toolbar === null ? null : $this->prepareList($today),
			'ENTRY_PARAMS' => [
				'map' => $mapProvider->getMapParams(),
				'today' => $today,
				'utcOffset' => $utcOffset,
				'pageTitles' => $pageTitles,
				'toolbar' => $toolbar === null ? null : [
					...self::TOOLBAR_IDS,
					'filterId' => self::FILTER_ID,
					'legacySteps' => $toolbar['LEGACY_STEPS'] ?? [],
				],
				'list' => $toolbar === null ? null : ['gridId' => DayGrid::GRID_ID, 'sourceId' => self::LIST_SOURCE_ID],
				'onboarding' => $this->getOnboardingProvider()->get(true)->toArray(),
				'routing' => ['mode' => $routingMode->value],
			],
		];
	}

	/**
	 * The grid of the view «List». The page comes with an empty grid: the section asks the grid for the stops of its
	 * date once the view is opened and the day is loaded, and the grid reloads itself by the address of the page.
	 * The day is read on the master: the grid is asked right after a change the panel already shows.
	 *
	 * @return array{
	 *     GRID_ID: string,
	 *     SOURCE_ID: string,
	 *     COLUMNS: list<array<string, mixed>>,
	 *     ROWS: list<array<string, mixed>>,
	 *     STUB?: string,
	 * }
	 */
	protected function prepareList(string $today): array
	{
		$grid = $this->getDayGrid();
		$list = [
			'GRID_ID' => DayGrid::GRID_ID,
			'SOURCE_ID' => self::LIST_SOURCE_ID,
			'COLUMNS' => $grid->columns(),
			'ROWS' => [],
		];
		if (!$this->isListRequest())
		{
			return $list;
		}

		$value = $this->request->get('date');
		$date = DayGrid::dateOf(is_string($value) ? $value : null, $today);
		$drivers = [];
		$zones = [];
		try
		{
			$criteria = $this->readListCriteria();
		}
		catch (\JsonException | \InvalidArgumentException)
		{
			$list['STUB'] = $this->listStub(self::LIST_NOTHING_POSE, 'STAFFTRACK_DELIVERIES_LIST_FILTER_ERROR');

			return $list;
		}

		if ($criteria === null)
		{
			$day = $this->getDayProvider()->get($date, fromMaster: true, withDrivers: false);
			$drivers = $this->listDriverIds();
			$zones = $this->listZoneIds();
			$list['ROWS'] = $grid->rows($day, $drivers, $zones, withRoutes: true);
		}
		else
		{
			try
			{
				$day = $this->getDayProvider()->getMatching($date, $criteria, fromMaster: true, withDrivers: false);
			}
			catch (VisitActivityCompletionUnavailable)
			{
				$list['STUB'] = $this->listStub(self::LIST_NOTHING_POSE, 'STAFFTRACK_DELIVERIES_LIST_FILTER_ERROR');

				return $list;
			}
			$list['ROWS'] = $grid->rows($this->selectMatchedRows($day), withRoutes: true);
		}

		if ($list['ROWS'] === [])
		{
			$hasVisits = ($day['run']['groups'] ?? []) !== [] || $day['looseVisits'] !== [];
			$list['STUB'] = match (true)
			{
				$hasVisits && $criteria !== null && !$criteria->isEmpty() => $this->listStub(
					self::LIST_NOTHING_POSE,
					'STAFFTRACK_DELIVERIES_LIST_FILTER_EMPTY',
					reset: true,
				),
				$hasVisits && $zones !== [] => $this->listStub(
					self::LIST_NOTHING_POSE,
					'STAFFTRACK_DELIVERIES_LIST_FILTER_EMPTY',
				),
				$hasVisits && $drivers !== [] => $this->listStub(
					self::LIST_NOTHING_POSE,
					'STAFFTRACK_DELIVERIES_LIST_PICKED_EMPTY',
				),
				$day['date'] < $today => $this->listStub(self::LIST_EMPTY_POSE, 'STAFFTRACK_DELIVERIES_LIST_EMPTY_PAST_TITLE'),
				default => $this->listStub(
					self::LIST_EMPTY_POSE,
					'STAFFTRACK_DELIVERIES_LIST_EMPTY_TITLE',
					'STAFFTRACK_DELIVERIES_LIST_EMPTY_TEXT',
				),
			};
		}

		return $list;
	}

	private function readListCriteria(): ?FilterCriteria
	{
		$query = $this->request->get('query');
		$criteria = $this->request->get('criteria');
		if ($query === null && $criteria === null)
		{
			return null;
		}

		if (is_string($criteria))
		{
			$criteria = json_decode($criteria, true, flags: JSON_THROW_ON_ERROR);
		}
		if ($criteria !== null && !is_array($criteria))
		{
			throw new \InvalidArgumentException('The visit filter must be an array');
		}

		return FilterCriteria::fromRequest(is_string($query) ? $query : '', $criteria ?? []);
	}

	private function selectMatchedRows(array $day): array
	{
		if (!isset($day['matched']))
		{
			return $day;
		}

		$matchingStops = [];
		$matchingVisits = [];
		foreach ($day['matched'] as $match)
		{
			if ($match['stopId'] !== null)
			{
				$matchingStops[$match['stopId']] = true;
			}
			elseif ($match['visitId'] !== null)
			{
				$matchingVisits[$match['visitId']] = true;
			}
		}
		if ($day['run'] !== null)
		{
			foreach ($day['run']['groups'] as &$group)
			{
				$group['stops'] = array_values(array_filter(
					$group['stops'],
					static fn (array $stop): bool => isset($matchingStops[$stop['id']]),
				));
			}
			unset($group);
		}
		$day['looseVisits'] = array_values(array_filter(
			$day['looseVisits'],
			static fn (array $visit): bool => isset($matchingVisits[$visit['activityId'] ?? $visit['id']]),
		));

		return $day;
	}

	/**
	 * The stub of the grid: the marshmallow above the title and the text. The grid prints a stub of a string as HTML.
	 */
	private function listStub(string $pose, string $titleCode, ?string $textCode = null, bool $reset = false): string
	{
		// The words have the typography of the empty day of the panel, not the large stub of the grid
		$text = $textCode === null
			? ''
			: '<p class="ui-text --md stafftrack-deliveries-list-empty__text">'
				. htmlspecialcharsbx((string)Loc::getMessage($textCode))
				. '</p>'
		;

		return '<div class="stafftrack-deliveries-list-empty" data-testid="stafftrack-deliveries-list-empty">'
			. '<div class="ui-illustration --' . $pose . '"'
			. ' style="--ui-illustration-size: ' . self::LIST_MASCOT_SIZE . 'px" aria-hidden="true"'
			. ' data-testid="stafftrack-deliveries-empty-mascot"></div>'
			. '<h3 class="ui-headline --sm --accent --align-center stafftrack-deliveries-list-empty__title">'
			. htmlspecialcharsbx((string)Loc::getMessage($titleCode))
			. '</h3>'
			. $text
			. ($reset ? '<button type="button" class="ui-btn ui-btn-light-border"'
				. ' data-testid="stafftrack-deliveries-filter-reset">'
				. htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_LIST_FILTER_RESET'))
				. '</button>' : '')
			. '</div>'
		;
	}

	/**
	 * The drivers picked in the filter of the page: the section sends them with the request of the grid.
	 *
	 * @return list<int>
	 */
	protected function listDriverIds(): array
	{
		$value = $this->request->get('drivers');
		if (!is_string($value) || $value === '')
		{
			return [];
		}

		$ids = array_map('intval', explode(',', $value));

		return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
	}

	/**
	 * The zones picked in the filter of the page: the section sends them with the request of the grid.
	 *
	 * @return list<int>
	 */
	protected function listZoneIds(): array
	{
		$value = $this->request->get('zones');
		if (!is_string($value) || $value === '')
		{
			return [];
		}

		$ids = array_map('intval', explode(',', $value));

		return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
	}

	protected function isListRequest(): bool
	{
		return $this->request->get('grid_id') === DayGrid::GRID_ID;
	}

	protected function getDayGrid(): DayGrid
	{
		return new DayGrid();
	}

	protected function getDayProvider(): DayProvider
	{
		return new DayProvider($this->getCurrentUserId());
	}

	protected function getOnboardingProvider(): OnboardingProvider
	{
		return new OnboardingProvider($this->getCurrentUserId());
	}

	protected function getRoutingModeProvider(): RoutingModeProvider
	{
		return new RoutingModeProvider();
	}

	/**
	 * The header of the page holds the action of the page, the search with the filter and the date; a section in a
	 * slider frame keeps them in its own header.
	 */
	protected function prepareToolbar(): ?array
	{
		if ($this->isSliderFrame() || !Loader::includeModule('ui'))
		{
			return null;
		}

		$description = $this->getFilterDescription();

		return [
			'IDS' => self::TOOLBAR_IDS,
			'IS_ZONES' => $this->isZonesMode(),
			'MENU' => $this->prepareMenu(),
			'LEGACY_STEPS' => $description['legacySteps'] ?? [],
			'FILTER' => [
				'FILTER_ID' => $description['filterId'],
				'FILTER' => $description['fields'],
				'FILTER_PRESETS' => $description['presets'],
				'ENABLE_LABEL' => true,
				'ENABLE_LIVE_SEARCH' => true,
				'RESET_TO_DEFAULT_MODE' => false,
			],
		];
	}

	/**
	 * The menu of the page above its title: the deliveries and their zones. The section switches its mode by the tabs
	 * in place, with the map kept, and marks the tab of the mode shown; the addresses open the mode with the page.
	 *
	 * @return array{ID: string, ITEMS: list<array<string, mixed>>}
	 */
	protected function prepareMenu(): array
	{
		$path = (string)$this->request->getRequestedPageDirectory() . '/';
		$isZones = $this->isZonesMode();
		$item = static fn (string $id, string $code, string $mode, bool $isActive): array => [
			'ID' => $id,
			'TEXT' => (string)Loc::getMessage($code),
			'URL' => $path . '?mode=' . $mode,
			'ON_CLICK' => 'BX.Event.EventEmitter.emit("' . self::OPEN_MODE_EVENT . '",'
				. ' new BX.Event.BaseEvent({ data: { mode: "' . $mode . '" } }));',
			'IS_ACTIVE' => $isActive,
		];
		// The tab starts from the number of the opening and follows the pull of the counter of the user by its code
		$counter = ['COUNTER_ID' => DeliveriesMenuCounter::CODE, 'COUNTER' => $this->menuCounterValue];

		return [
			'ID' => self::MENU_ID,
			'ITEMS' => [
				$item('deliveries', 'STAFFTRACK_DELIVERIES_MENU_DELIVERIES', 'runs', !$isZones) + $counter,
				$item('zones', 'STAFFTRACK_DELIVERIES_MENU_ZONES', 'zones', $isZones),
			],
		];
	}

	protected function getFilterDescription(): array
	{
		$userId = $this->getCurrentUserId();
		$cards = (new UserCards())->get([$userId]);
		$filter = new FilterDescription(withRoutingProblems: true);
		$description = $filter->build(
			$this->listZoneItems(),
			(new VisitSlotProvider())->list(),
			$userId,
			$cards[$userId]['name'] ?? '',
		);
		FilterPresetSynchronizer::synchronize(
			$userId,
			self::FILTER_ID,
			$description['presets'],
			['all'],
			$filter->presetAdditions(),
		);
		$options = new Options(self::FILTER_ID);

		$usesLegacyStep = false;
		$legacySteps = [];
		foreach ($options->getPresets() ?? [] as $presetId => $preset)
		{
			$fields = $preset['fields'] ?? [];
			$savedStep = $fields[FilterSpec::FIELD_STEP] ?? null;
			if (
				is_string($savedStep)
				&& in_array($savedStep, ['unassigned', 'awaitingIssue', 'awaitingMarks'], true)
				&& empty($fields['VISIT_DATE_from'])
				&& empty($fields['VISIT_DATE_to'])
			)
			{
				$legacySteps[$presetId] = $savedStep;
			}
			$usesLegacyStep = $usesLegacyStep
				|| in_array(FilterSpec::STEP_AWAITING_MARKS, (array)($fields['STEP'] ?? []), true);
		}

		if ($usesLegacyStep)
		{
			foreach ($description['fields'] as &$field)
			{
				if ($field['id'] === FilterSpec::FIELD_STEP)
				{
					$field['items'][FilterSpec::STEP_AWAITING_MARKS] =
						Loc::getMessage('STAFFTRACK_DELIVERIES_FILTER_STEP_AWAITING_MARKS');
					break;
				}
			}
			unset($field);
		}

		return $description + ['legacySteps' => $legacySteps];
	}

	/**
	 * The zones of the portal by title, namesakes by identifier; the filter escapes the titles itself.
	 *
	 * @return array<int, string> zone id => title
	 */
	protected function listZoneItems(): array
	{
		$zones = $this->getZoneProvider()->listTitles();
		usort(
			$zones,
			static fn (array $left, array $right): int
				=> [mb_strtolower($left['title']), $left['id']] <=> [mb_strtolower($right['title']), $right['id']],
		);

		return array_column($zones, 'title', 'id');
	}

	protected function getZoneProvider(): ZoneProvider
	{
		return new ZoneProvider();
	}

	private function isZonesMode(): bool
	{
		return $this->request->get('mode') === 'zones';
	}

	protected function isSliderFrame(): bool
	{
		return $this->request->get('IFRAME') === 'Y';
	}

	protected function getAvailabilityProvider(): DeliveriesAvailabilityProvider
	{
		return new DeliveriesAvailabilityProvider();
	}

	protected function menuCounter(): DeliveriesMenuCounter
	{
		return new DeliveriesMenuCounter();
	}

	protected function getMapProvider(): OfficesMapProvider
	{
		return new OfficesMapProvider();
	}

	protected function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	/**
	 * Offset of the time zone of the current user from the server one, in seconds.
	 */
	protected function getUserTimeOffset(): int
	{
		return (int)\CTimeZone::GetOffset();
	}

	/**
	 * Offset of the time zone of the current user from UTC, in seconds.
	 */
	private function getUserUtcOffset(): int
	{
		return (int)date('Z') + $this->getUserTimeOffset();
	}

	/**
	 * The client counts today from the same offset, so both sides agree on the date.
	 */
	private function getUserToday(int $utcOffset): string
	{
		return gmdate('Y-m-d', time() + $utcOffset);
	}
}
