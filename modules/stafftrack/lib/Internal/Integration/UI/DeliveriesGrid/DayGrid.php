<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\UI\DeliveriesGrid;

use Bitrix\Main\Context;
use Bitrix\Main\Grid\Options;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverColors;
use Bitrix\StaffTrack\Public\Provider\Delivery\DayProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;

/**
 * The view «List» of the deliveries: the stops of a date in the grid of the portal, a collapsible group for each
 * driver after the group of the stops without a driver, in the order the run gives the drivers.
 *
 * With routing enabled, the client fills the arrivals, route summary and day-end marker from its current plan.
 *
 * @phpstan-import-type Day from DayProvider
 * @phpstan-import-type RunGroup from RunProvider
 * @phpstan-import-type RunStop from RunProvider
 */
final class DayGrid
{
	public const GRID_ID = 'STAFFTRACK_DELIVERIES_LIST';
	public const NO_DRIVER_KEY = 'none';

	public const COLUMN_SELECT = 'SELECT';
	public const COLUMN_NUMBER = 'NUMBER';
	public const COLUMN_CLIENT = 'CLIENT';
	public const COLUMN_ADDRESS = 'ADDRESS';
	public const COLUMN_TIME = 'TIME';
	public const COLUMN_ACTIONS = 'ACTIONS';
	public const COLUMN_MENU = 'MENU';

	// The place of a stop in its route: the line from number to number runs below the first and above the last
	private const ROUTE_FIRST = 'first';
	private const ROUTE_MIDDLE = 'middle';
	private const ROUTE_LAST = 'last';

	// The reason of a stop pinned to its driver by hand
	private const REASON_MANUAL = 'manual';
	private const NO_DRIVER_COLOR = '#ff5752';

	private const WHITE_DIGIT = 'light';
	private const DARK_DIGIT = 'dark';
	// WCAG 2.1 for the number on a pin, as the map counts it
	private const MIN_DIGIT_CONTRAST = 4.5;

	public function __construct(private readonly GroupHeader $header = new GroupHeader())
	{
	}

	/**
	 * @return list<array{id: string, name: string, default: bool, sort: false, resizeable: false, width: int}>
	 */
	public function columns(): array
	{
		$column = static fn (string $id, string $code, int $width): array => [
			'id' => $id,
			'name' => $code === '' ? '' : (string)Loc::getMessage($code),
			'default' => true,
			'sort' => false,
			// Otherwise the grid applies saved widths even with its resize controls disabled.
			'resizeable' => false,
			'width' => $width,
		];

		return [
			$column(self::COLUMN_SELECT, '', 38),
			$column(self::COLUMN_NUMBER, 'STAFFTRACK_DELIVERIES_GRID_COLUMN_NUMBER', 80),
			$column(self::COLUMN_CLIENT, 'STAFFTRACK_DELIVERIES_GRID_COLUMN_CLIENT', 180),
			$column(self::COLUMN_ADDRESS, 'STAFFTRACK_DELIVERIES_GRID_COLUMN_ADDRESS', 176),
			$column(self::COLUMN_TIME, 'STAFFTRACK_DELIVERIES_GRID_COLUMN_TIME', 120),
			$column(self::COLUMN_ACTIONS, 'STAFFTRACK_DELIVERIES_GRID_COLUMN_ACTIONS', 190),
			$column(self::COLUMN_MENU, '', 44),
		];
	}

	/**
	 * @param array<array-key, mixed> $groupIds
	 */
	public function setGroupsCollapsed(array $groupIds, bool $collapsed): bool
	{
		foreach ($groupIds as $id)
		{
			if (!is_string($id) || preg_match('/^group_(?:' . self::NO_DRIVER_KEY . '|[1-9][0-9]*)$/D', $id) !== 1)
			{
				return false;
			}
		}

		if ($groupIds === [])
		{
			return true;
		}

		$options = new Options(self::GRID_ID);
		$saved = array_filter($options->getCollapsedGroups() ?? [], 'is_string');
		$updated = $collapsed
			? array_unique(array_merge($saved, $groupIds))
			: array_diff($saved, $groupIds)
		;
		$options->setCollapsedGroups(array_values($updated));

		return true;
	}

	/**
	 * The head of each group goes before its stops; a group is collapsed and expanded by the grid itself. The drivers
	 * picked in the filter of the page leave their groups alone, without the stops without a driver, as the widget of
	 * the map shows them. The zones picked leave the stops that lie in any of them, a group without such a stop is
	 * left out.
	 *
	 * @param Day $day
	 * @param list<int> $driverIds the drivers picked, none for the whole day
	 * @param list<int> $zoneIds the zones picked, none for the whole day
	 * @return list<array<string, mixed>>
	 */
	public function rows(array $day, array $driverIds = [], array $zoneIds = [], bool $withRoutes = false): array
	{
		$picked = array_fill_keys($driverIds, true);
		$pickedZones = array_fill_keys($zoneIds, true);
		$isInPickedZone = static fn (array $stop): bool => $pickedZones === []
			|| array_intersect_key(array_flip($stop['zoneIds']), $pickedZones) !== [];
		$hasMatches = isset($day['matched']);
		$isListedDriverless = static fn (array $stop): bool => $hasMatches || (
			!$stop['issued'] && !$stop['activityDeleted'] && empty($stop['isCancelled']) && empty($stop['deliveryStatus'])
		);
		$groups = $day['run']['groups'] ?? [];
		// The stops of the run without a driver, then the visits of the date without a stop, as the page lists them
		$driverlessStops = [];
		$driverGroups = [];
		foreach ($groups as $group)
		{
			$group['stops'] = array_values(array_filter($group['stops'], $isInPickedZone));
			if ($group['driverId'] === null)
			{
				foreach (array_filter($group['stops'], $isListedDriverless) as $stop)
				{
					$driverlessStops[] = [$stop, false];
				}
			}
			elseif ($group['stops'] !== [] && ($picked === [] || isset($picked[$group['driverId']])))
			{
				$driverGroups[] = $group;
			}
		}
		foreach ($day['looseVisits'] as $visit)
		{
			if ($isInPickedZone($visit) && $isListedDriverless($visit))
			{
				$driverlessStops[] = [$visit, true];
			}
		}
		$driverGroups = $this->byName($driverGroups);
		if ($picked !== [])
		{
			$driverlessStops = [];
		}

		$date = (string)$day['date'];
		$rows = [];
		if ($driverlessStops !== [])
		{
			$head = $this->header->renderDriverless(count($driverlessStops));
			$rows[] = $this->headRow(self::NO_DRIVER_KEY, $head, $date);
			foreach ($driverlessStops as [$stop, $isLoose])
			{
				$rows[] = $this->stopRow(self::NO_DRIVER_KEY, $stop, null, $isLoose);
			}
		}

		foreach ($driverGroups as $group)
		{
			$key = (string)$group['driverId'];
			$color = $this->colorOf($group);
			$head = $this->header->render($group, $color, $this->windowText($group), $withRoutes);
			$rows[] = $this->headRow($key, $head, $date);
			$last = count($group['stops']) - 1;
			$newTail = self::newTailStart($group['stops']);
			foreach ($group['stops'] as $index => $stop)
			{
				if ($index === $newTail)
				{
					$rows[] = $this->newTailRow($key);
				}
				$route = match (true)
				{
					$last === 0 => null,
					// The line breaks on the line of the new stops and goes on from the number of the first of them
					$index === $newTail => $index === $last ? null : self::ROUTE_FIRST,
					$index === 0 => self::ROUTE_FIRST,
					$index === $last => self::ROUTE_LAST,
					default => self::ROUTE_MIDDLE,
				};
				$rows[] = $this->stopRow($key, $stop, $color, route: $route, withRoutes: $withRoutes);
			}
			if ($withRoutes)
			{
				$rows[] = $this->dayEndRow($key);
			}
		}

		return $rows;
	}

	/** @return array<string, mixed> */
	private function dayEndRow(string $key): array
	{
		return [
			'id' => 'day-end-' . $key,
			'parent_group_id' => $key,
			'not_count' => true,
			'draggable' => false,
			'columns' => [
				self::COLUMN_NUMBER => '<span class="stafftrack-deliveries-list-day-end"'
					. ' data-testid="stafftrack-deliveries-list-day-end"></span>',
			],
			'attrs' => [
				'data-group-id' => $key,
				'data-type' => 'day-end',
				'hidden' => 'hidden',
			],
		];
	}

	/** @param RunStop $stop */
	private function timeHtml(array $stop, bool $withRoutes): string
	{
		$window = htmlspecialcharsbx($this->window($stop['windowFrom'], $stop['windowTo']));
		if (!$withRoutes)
		{
			return $window;
		}

		return '<span class="stafftrack-deliveries-list-time">'
			. '<span class="stafftrack-deliveries-list-time__arrival"'
			. ' data-testid="stafftrack-deliveries-list-arrival" hidden></span>'
			. ($window === '' ? '' : '<span class="stafftrack-deliveries-list-time__window">' . $window . '</span>')
			. '</span>'
		;
	}

	/**
	 * The drivers go by name in the language of the user, as the widget of the map lists them, then by ID.
	 *
	 * @param list<RunGroup> $groups
	 * @return list<RunGroup>
	 */
	private function byName(array $groups): array
	{
		$collator = class_exists(\Collator::class) ? new \Collator(LANGUAGE_ID) : null;
		usort(
			$groups,
			static function (array $left, array $right) use ($collator): int {
				$leftName = (string)($left['driverName'] ?? '');
				$rightName = (string)($right['driverName'] ?? '');
				$byName = $collator?->compare($leftName, $rightName) ?? strcmp($leftName, $rightName);

				return $byName ?: ((int)$left['driverId'] <=> (int)$right['driverId']);
			},
		);

		return $groups;
	}

	/**
	 * The date the grid shows: the one of the address of the page, today when it is not a date.
	 */
	public static function dateOf(?string $value, string $today): Date
	{
		$value = (string)$value;
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate(
			(int)substr($value, 5, 2),
			(int)substr($value, 8, 2),
			(int)substr($value, 0, 4),
		))
		{
			return new Date($value, 'Y-m-d');
		}

		return new Date($today, 'Y-m-d');
	}

	/**
	 * A head carries the date it was drawn for: the page checks the grid shows the day it has loaded.
	 *
	 * @return array<string, mixed>
	 */
	private function headRow(string $key, string $html, string $date): array
	{
		return [
			'id' => 'group_' . $key,
			'group_id' => $key,
			'custom' => $html,
			'has_child' => true,
			'not_count' => true,
			'draggable' => false,
			'expand' => true,
			'attrs' => ['data-group-id' => $key, 'data-type' => 'group', 'data-date' => $date],
		];
	}

	/**
	 * The key of a stop is the one of the page: its id, or «v» and the activity of a visit without a stop. A stop of a
	 * route carries its place in it and the color of the route, for the line from number to number.
	 *
	 * @param RunStop $stop
	 * @param string|null $color The color of the route, none for the stops without a driver
	 * @return array<string, mixed>
	 */
	private function stopRow(
		string $key,
		array $stop,
		?string $color,
		bool $isLoose = false,
		?string $route = null,
		bool $withRoutes = false,
	): array
	{
		$stopKey = $isLoose ? 'v' . (int)($stop['activityId'] ?? $stop['id']) : (string)$stop['id'];
		$attrs = ['data-group-id' => $key, 'data-stop-key' => $stopKey];
		// A stop of the runs can be moved and changed by the page; a visit without a stop cannot
		if (!$isLoose)
		{
			$attrs['data-stop-id'] = (string)(int)$stop['id'];
		}
		// A visit the manager cancelled with no mark waits for the logist and can no longer be marked.
		if (!empty($stop['isCancelled']) && empty($stop['deliveryStatus']))
		{
			$attrs['data-cancelled'] = 'Y';
		}
		if ($route !== null && $color !== null)
		{
			$attrs['data-route'] = $route;
			$attrs['style'] = '--stafftrack-deliveries-list-route: ' . htmlspecialcharsbx($color);
		}

		return [
			'id' => 'stop_' . $stopKey,
			'parent_group_id' => $key,
			'draggable' => false,
			'columns' => [
				self::COLUMN_SELECT => $isLoose
					? ''
					: '<span class="stafftrack-deliveries-list-check" data-testid="stafftrack-deliveries-list-check"></span>',
				self::COLUMN_NUMBER => $this->numberHtml($stop, $color, $isLoose),
				self::COLUMN_CLIENT => $this->clientHtml($stop),
				self::COLUMN_ADDRESS => $this->addressHtml($stop),
				self::COLUMN_TIME => $this->timeHtml($stop, $withRoutes),
				self::COLUMN_ACTIONS => '<span class="stafftrack-deliveries-list-actions"'
					. ' data-testid="stafftrack-deliveries-list-actions">'
					. '<span class="stafftrack-deliveries-list-driver"></span></span>',
				// A visit without a stop has a menu as well: a past one is moved to another date from it
				self::COLUMN_MENU => $this->menuHtml(),
			],
			'attrs' => $attrs,
		];
	}

	/**
	 * The first of the new stops an issued route got after its issue, when they all go after the issued ones, as the
	 * card of the driver tells them apart; null otherwise. A stop whose deal activity is deleted is not new.
	 *
	 * @param list<RunStop> $stops
	 */
	public static function newTailStart(array $stops): ?int
	{
		$isNew = static fn (array $stop): bool => empty($stop['issued']) && empty($stop['activityDeleted']);
		$isIssued = array_filter($stops, static fn (array $stop): bool => !empty($stop['issued'])) !== [];
		$first = null;
		foreach ($stops as $index => $stop)
		{
			if ($first === null && $isNew($stop))
			{
				$first = $index;
			}
			elseif ($first !== null && !$isNew($stop))
			{
				return null;
			}
		}

		return $isIssued ? $first : null;
	}

	/**
	 * The line before the new stops of an issued route: no stop, no actions, collapsed with its group. Its text goes
	 * from the start of the row, as in the card of the driver, and the line of the route breaks on it. It is a row of
	 * cells, not one drawn across them: the grid hides the rows of a collapsed group by their group and passes such a
	 * row by.
	 *
	 * @return array<string, mixed>
	 */
	private function newTailRow(string $key): array
	{
		$text = htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_NEW_AFTER_ISSUE'));

		return [
			'id' => 'new-tail-' . $key,
			'parent_group_id' => $key,
			'not_count' => true,
			'draggable' => false,
			'columns' => [
				self::COLUMN_NUMBER => '<span class="stafftrack-deliveries-list-new-tail"'
					. ' data-testid="stafftrack-deliveries-list-new-tail">' . $text . '</span>',
			],
			'attrs' => [
				'data-group-id' => $key,
				'data-type' => 'new-tail',
			],
		];
	}

	/**
	 * The color of the route as the page shows it: the color the run sends, or the one of the driver's ID.
	 *
	 * @param RunGroup $group
	 */
	private function colorOf(array $group): string
	{
		$color = (string)($group['color'] ?? '');
		if ($color !== '')
		{
			return strtolower(DriverColors::LEGACY_COLORS[strtolower($color)] ?? $color);
		}

		return DriverColors::PALETTE[abs((int)$group['driverId']) % count(DriverColors::PALETTE)];
	}

	/**
	 * The handle the stop is dragged by goes before its number, as in the lists of the widget; an issued stop the server
	 * does not let reorder keeps the place empty. The page shows the handle on the stops it may move
	 *
	 * @param RunStop $stop
	 */
	private function numberHtml(array $stop, ?string $color, bool $isLoose): string
	{
		$lead = '';
		if (!$isLoose && (empty($stop['issued']) || !empty($stop['canReorder'])))
		{
			$lead = '<span class="stafftrack-deliveries-list-lead --grip" draggable="true" aria-hidden="true"'
				. ' data-testid="stafftrack-deliveries-list-grip">'
				. '<span class="ui-icon-set --drag-l" aria-hidden="true"></span></span>'
			;
		}

		return '<span class="stafftrack-deliveries-list-number">'
			. ($lead === '' ? '<span class="stafftrack-deliveries-list-lead"></span>' : $lead)
			. $this->pinHtml($stop, $color)
			. '</span>'
		;
	}

	/**
	 * @param RunStop $stop
	 */
	private function pinnedIconHtml(array $stop): string
	{
		$isPinned = ($stop['driverId'] ?? null) !== null
			&& empty($stop['issued'])
			&& (!empty($stop['isPinned']) || ($stop['reason']['code'] ?? null) === self::REASON_MANUAL)
		;
		if (!$isPinned)
		{
			return '';
		}

		return sprintf(
			'<span class="stafftrack-deliveries-stop-pin" role="img" aria-label="%1$s" title="%1$s"'
				. ' data-testid="stafftrack-deliveries-list-pinned">'
				. '<span class="ui-icon-set --o-pin" aria-hidden="true"></span></span>',
			htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_STOP_PINNED')),
		);
	}

	/**
	 * The button of the menu of a stop stays hidden until the page knows what the user may do with the stop.
	 */
	private function menuHtml(): string
	{
		return sprintf(
			'<button type="button" class="stafftrack-deliveries-list-row__menu" aria-haspopup="menu"'
				. ' aria-expanded="false" aria-label="%s" data-testid="stafftrack-deliveries-runs-stop-menu" hidden>'
				. '<span class="ui-icon-set --more-l" aria-hidden="true"></span></button>',
			htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_STOP_MENU')),
		);
	}

	/**
	 * @param RunStop $stop
	 */
	private function pinHtml(array $stop, ?string $color): string
	{
		if ($color === null)
		{
			return sprintf(
				'<span class="stafftrack-deliveries-list-pin --no-driver" style="--stafftrack-deliveries-list-pin: %s">'
					. '<span class="ui-icon-set --s-alert-accent" aria-hidden="true"></span></span>'
					. '<span class="stafftrack-deliveries-list-pin__number">%s</span>',
				self::NO_DRIVER_COLOR,
				htmlspecialcharsbx(GroupHeader::noDriverTitle()),
			);
		}

		return sprintf(
			'<span class="stafftrack-deliveries-list-pin --%s" style="--stafftrack-deliveries-list-pin: %s">%d</span>',
			$this->digitTone($color),
			htmlspecialcharsbx($color),
			(int)$stop['number'],
		);
	}

	/**
	 * @param RunStop $stop
	 */
	private function clientHtml(array $stop): string
	{
		// A deal without a client shows a dash, as the old list did: the link of the deal follows anyway
		$clientName = trim((string)($stop['clientName'] ?? ''));
		$name = $stop['restricted']
			? (string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_RESTRICTED')
			: ($clientName === '' ? '—' : $clientName);
		$html = '<span class="stafftrack-deliveries-list-cell__client">'
			. $this->pinnedIconHtml($stop)
			. '<span class="stafftrack-deliveries-list-cell__title">' . htmlspecialcharsbx($name) . '</span>'
			. '</span>'
		;

		$dealId = (int)($stop['dealId'] ?? 0);
		$dealUrl = (string)($stop['dealUrl'] ?? '');
		if (!$stop['restricted'] && $dealId > 0 && $dealUrl !== '')
		{
			$html .= sprintf(
				'<a class="stafftrack-deliveries-list-cell__link" href="%s"'
					. ' data-testid="stafftrack-deliveries-list-deal">%s</a>',
				htmlspecialcharsbx($dealUrl),
				htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_DEAL', ['#ID#' => $dealId])),
			);
		}

		return $html . '<span class="stafftrack-deliveries-list-stop-info"'
			. ' data-testid="stafftrack-deliveries-list-client-info"></span>'
		;
	}

	/**
	 * @param RunStop $stop
	 */
	private function addressHtml(array $stop): string
	{
		$html = '<span class="stafftrack-deliveries-list-cell__title">'
			. htmlspecialcharsbx((string)($stop['address'] ?? ''))
			. '</span>'
			. '<span class="stafftrack-deliveries-list-stop-info"'
			. ' data-testid="stafftrack-deliveries-list-address-info"></span>'
		;
		$comment = trim((string)($stop['comment'] ?? ''));
		if ($comment !== '')
		{
			$html .= '<span class="stafftrack-deliveries-list-cell__note">' . htmlspecialcharsbx($comment) . '</span>';
		}

		return $html;
	}

	/**
	 * @param RunGroup $group
	 */
	private function windowText(array $group): string
	{
		return $this->window($group['windowFrom'], $group['windowTo'], true);
	}

	/**
	 * Minutes from midnight as times of day of the culture, empty when neither end is known. A window with one end
	 * starts the cell of a stop and runs on in the line of the head of a group, so the head has phrases of its own.
	 */
	private function window(?int $from, ?int $to, bool $inLine = false): string
	{
		if ($from !== null && $to !== null)
		{
			return (string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_WINDOW', [
				'#TIME_FROM#' => $this->timeOfDay($from),
				'#TIME_TO#' => $this->timeOfDay($to),
			]);
		}

		if ($from !== null)
		{
			return (string)Loc::getMessage(
				$inLine ? 'STAFFTRACK_DELIVERIES_GRID_GROUP_WINDOW_FROM' : 'STAFFTRACK_DELIVERIES_GRID_WINDOW_FROM',
				['#TIME_FROM#' => $this->timeOfDay($from)],
			);
		}

		if ($to !== null)
		{
			return (string)Loc::getMessage(
				$inLine ? 'STAFFTRACK_DELIVERIES_GRID_GROUP_WINDOW_TO' : 'STAFFTRACK_DELIVERIES_GRID_WINDOW_TO',
				['#TIME_TO#' => $this->timeOfDay($to)],
			);
		}

		return '';
	}

	private function timeOfDay(int $minutes): string
	{
		// The culture keeps the short time in the format of PHP already
		$format = Context::getCurrent()?->getCulture()?->getShortTimeFormat() ?: 'H:i';

		return gmdate($format, $minutes * 60);
	}

	/**
	 * White while it is readable on the color, dark otherwise, as the pins of the map choose it.
	 */
	private function digitTone(string $hex): string
	{
		if (preg_match('/^#[\da-f]{6}$/i', $hex) !== 1)
		{
			return self::WHITE_DIGIT;
		}

		$luminance = 0.0;
		foreach ([[1, 0.2126], [3, 0.7152], [5, 0.0722]] as [$offset, $weight])
		{
			$channel = hexdec(substr($hex, $offset, 2)) / 255;
			$luminance += $weight * ($channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4);
		}

		return 1.05 / ($luminance + 0.05) >= self::MIN_DIGIT_CONTRAST ? self::WHITE_DIGIT : self::DARK_DIGIT;
	}
}
