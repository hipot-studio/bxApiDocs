<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\UI\DeliveriesGrid;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;

/**
 * The head of a group of the grid «List», as a driver is shown in the widget of the map: the bar of the color of
 * the route, the avatar, the name with the stop count, and a line of the zones and the time window.
 * The order of an issued sheet changed since the issue: a badge says so before the menu, as the card of the driver.
 * The place of the actions before the menu stays empty: the page fills it.
 *
 * @phpstan-import-type RunGroup from RunProvider
 */
final class GroupHeader
{
	/**
	 * @param RunGroup $group
	 * @param string $color the color of the route the page shows
	 * @param string $window the time window of the route, empty when unknown
	 * @param bool $withRoutes the routes are on: the time of the issued stops changes with their order too
	 */
	public function render(array $group, string $color, string $window, bool $withRoutes = false): string
	{
		$name = self::nameOf($group);
		$zones = implode(', ', $group['zoneTitles']);
		$separator = $zones === '' ? '' : ' · ';
		$windowText = $window === '' ? '' : htmlspecialcharsbx($separator . $window);
		$windowHtml = $withRoutes
			? '<span data-route-window="' . $windowText . '" data-route-separator="' . $separator . '">'
				. $windowText . '</span>'
			: $windowText
		;

		$startBaseHtml = $withRoutes
			? '<span class="stafftrack-deliveries-list-group__base" data-route-start-base'
				. ' data-testid="stafftrack-deliveries-list-group-start-base" hidden></span>'
			: '';

		return sprintf(
			'<div class="stafftrack-deliveries-list-group" data-group-key="%1$d" data-driver-id="%1$d"'
				. ' style="--stafftrack-deliveries-list-group-color: %2$s"'
				. ' data-testid="stafftrack-deliveries-list-group">'
				. '<span class="stafftrack-deliveries-list-group__check"'
				. ' data-testid="stafftrack-deliveries-list-group-check"></span>'
				. '<span class="stafftrack-deliveries-list-group__bar" aria-hidden="true"></span>'
				. '%3$s'
				. '<span class="stafftrack-deliveries-list-group__body">'
				. '<span class="stafftrack-deliveries-list-group__line">'
				. '<button type="button" class="stafftrack-deliveries-list-group__select"'
				. ' data-testid="stafftrack-deliveries-list-group-name" title="%4$s">%4$s</button>'
				. '<span class="stafftrack-deliveries-list-group__count"'
				. ' data-testid="stafftrack-deliveries-list-group-count">%9$s</span>'
				. '</span>'
				. '<span class="stafftrack-deliveries-list-group__meta">%5$s</span>%8$s'
				. '</span>'
				. '<span class="stafftrack-deliveries-list-group__statuses">%7$s</span>'
				. '<span class="stafftrack-deliveries-list-group__actions"'
				. ' data-testid="stafftrack-deliveries-list-group-actions"></span>'
				. '<button type="button" class="stafftrack-deliveries-list-group__menu"'
				. ' aria-label="%6$s" aria-haspopup="menu"'
				. ' data-testid="stafftrack-deliveries-list-group-menu">'
				. '<span class="ui-icon-set --more-l" aria-hidden="true"></span>'
				. '</button>'
				. '</div>',
			(int)$group['driverId'],
			htmlspecialcharsbx($color),
			$this->avatar((string)($group['driverAvatar'] ?? ''), $name),
			htmlspecialcharsbx($name),
			htmlspecialcharsbx($zones) . $windowHtml,
			htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_GROUP_MENU', ['#NAME#' => $name])),
			empty($group['orderChanged']) ? '' : $this->orderChangedBadge($withRoutes),
			$startBaseHtml,
			htmlspecialcharsbx(self::stopsText($group['stopCount'])),
		);
	}

	/**
	 * The driver has to get the sheet again: the hint tells what to do, and with the routes that the time of the issued
	 * stops changed too (PRD Д-11, И-14).
	 */
	private function orderChangedBadge(bool $withRoutes): string
	{
		$hint = $withRoutes
			? 'STAFFTRACK_DELIVERIES_GRID_GROUP_ORDER_CHANGED_HINT_ROUTES'
			: 'STAFFTRACK_DELIVERIES_GRID_GROUP_ORDER_CHANGED_HINT'
		;

		return sprintf(
			'<span class="stafftrack-deliveries-list-group__badge" title="%s"'
				. ' data-testid="stafftrack-deliveries-list-group-order-changed">%s</span>',
			htmlspecialcharsbx((string)Loc::getMessage($hint)),
			htmlspecialcharsbx((string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_GROUP_ORDER_CHANGED')),
		);
	}

	/**
	 * The stops without a driver: no avatar and no menu, the number of the stops after the title. The place of the
	 * actions stays empty: the page puts «Distribute» there.
	 */
	public function renderDriverless(int $count): string
	{
		return sprintf(
			'<div class="stafftrack-deliveries-list-group --no-driver" data-group-key="%s"'
				. ' data-testid="stafftrack-deliveries-list-group-no-driver">'
				. '<span class="stafftrack-deliveries-list-group__check"'
				. ' data-testid="stafftrack-deliveries-list-group-check"></span>'
				. '<span class="stafftrack-deliveries-list-group__bar" aria-hidden="true"></span>'
				. '<span class="stafftrack-deliveries-list-group__body">'
				. '<span class="stafftrack-deliveries-list-group__line">'
				. '<button type="button" class="stafftrack-deliveries-list-group__select"'
				. ' data-testid="stafftrack-deliveries-list-group-name">%s</button>'
				. '<span class="stafftrack-deliveries-list-group__count"'
				. ' data-testid="stafftrack-deliveries-list-group-count">%s</span>'
				. '</span></span>'
				. '<span class="stafftrack-deliveries-list-group__actions"'
				. ' data-testid="stafftrack-deliveries-list-group-actions"></span>'
				. '</div>',
			DayGrid::NO_DRIVER_KEY,
			htmlspecialcharsbx(self::noDriverTitle()),
			htmlspecialcharsbx(self::stopsText($count)),
		);
	}

	public static function noDriverTitle(): string
	{
		return (string)Loc::getMessage('STAFFTRACK_DELIVERIES_GRID_NO_DRIVER');
	}

	private static function stopsText(int $count): string
	{
		$context = Application::getInstance()->getContext();
		$culture = $context?->getCulture();
		$formatted = $culture === null || ($context?->getLanguage() === 'ru' && $count < 10_000)
			? (string)$count
			: number_format($count, 0, $culture->getNumberDecimalSeparator(), $culture->getNumberThousandsSeparator())
		;

		return (string)Loc::getMessagePlural('STAFFTRACK_DELIVERIES_GRID_STOPS', $count, ['#COUNT#' => $formatted]);
	}

	/**
	 * The name of a driver, a dash for a user that is gone, as the old list showed it.
	 *
	 * @param RunGroup $group
	 */
	public static function nameOf(array $group): string
	{
		$name = trim((string)($group['driverName'] ?? ''));

		return $name === '' ? '—' : $name;
	}

	private function avatar(string $url, string $name): string
	{
		if ($url === '')
		{
			return '<span class="stafftrack-deliveries-list-group__avatar --empty" aria-hidden="true">'
				. '<span class="ui-icon-set --o-person" aria-hidden="true"></span>'
				. '</span>'
			;
		}

		return sprintf(
			'<img class="stafftrack-deliveries-list-group__avatar" src="%s" alt="%s" loading="lazy">',
			htmlspecialcharsbx($url),
			htmlspecialcharsbx($name),
		);
	}
}
