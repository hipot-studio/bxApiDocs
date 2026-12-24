<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Filter;

use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Filter\DateType;

Loc::loadMessages(__FILE__);

/**
 * The description of the deliveries filter in the format of main.ui.filter, built from plain inputs.
 *
 * @phpstan-type FilterField array<string, mixed>
 * @phpstan-type FilterPreset array{name: string, fields: array<string, list<string>>, default: bool}
 */
final class FilterDescription
{
	public const FILTER_ID = 'STAFFTRACK_DELIVERIES_RUNS';
	public const PRESET_PROBLEMS = 'problems';
	public const PRESET_FAILED = 'failed';
	public const PRESET_MINE = 'mine';
	public const PRESET_MANUAL = 'manual';

	private const SELECTOR_CONTEXT = 'STAFFTRACK_DELIVERIES_FILTER';
	private const STATE_PHRASES = [
		FilterSpec::STEP_UNASSIGNED => 'STAFFTRACK_DELIVERIES_FILTER_STATE_NONE',
		FilterSpec::STEP_AWAITING_ISSUE => 'STAFFTRACK_DELIVERIES_FILTER_STATE_WAITING',
		FilterSpec::STEP_UNISSUED_AFTER_ISSUE => 'STAFFTRACK_DELIVERIES_FILTER_STATE_UNISSUED_AFTER_ISSUE',
		FilterSpec::STEP_ISSUED => 'STAFFTRACK_DELIVERIES_FILTER_STATE_ISSUED',
		FilterSpec::STEP_DELIVERED => 'STAFFTRACK_DELIVERIES_FILTER_STATE_DELIVERED',
		FilterSpec::STEP_FAILED => 'STAFFTRACK_DELIVERIES_FILTER_STATE_FAILED',
		FilterSpec::STEP_CANCELLED => 'STAFFTRACK_DELIVERIES_FILTER_STATE_CANCELLED',
	];
	private const PROBLEM_PHRASES = [
		FilterSpec::PROBLEM_ADDRESS_NOT_FOUND => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_ADDRESS_NOT_FOUND',
		FilterSpec::PROBLEM_OUTSIDE_ZONES => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_OUTSIDE_ZONES',
		FilterSpec::PROBLEM_NO_DRIVERS => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_NO_DRIVERS',
		FilterSpec::PROBLEM_ACTIVITY_DELETED => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_ACTIVITY_DELETED',
		FilterSpec::PROBLEM_ACTIVITY_CLOSED => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_ACTIVITY_CLOSED',
		FilterSpec::PROBLEM_ORDER_CHANGED => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_ORDER_CHANGED',
	];
	private const ROUTING_PROBLEM_PHRASES = [
		FilterSpec::PROBLEM_LATE => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_LATE',
		FilterSpec::PROBLEM_AFTER_DAY_END => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_AFTER_DAY_END',
		FilterSpec::PROBLEM_FAR_FROM_ROAD => 'STAFFTRACK_DELIVERIES_FILTER_PROBLEM_FAR_FROM_ROAD',
	];
	private const ASSIGN_PHRASES = [
		FilterSpec::ASSIGN_MANUAL => 'STAFFTRACK_DELIVERIES_FILTER_ASSIGN_MANUAL',
		FilterSpec::ASSIGN_AUTO => 'STAFFTRACK_DELIVERIES_FILTER_ASSIGN_AUTO',
	];
	private const CHECKIN_PHRASES = [
		FilterSpec::CHECKIN_YES => 'STAFFTRACK_DELIVERIES_FILTER_CHECKIN_YES',
		FilterSpec::CHECKIN_NO => 'STAFFTRACK_DELIVERIES_FILTER_CHECKIN_NO',
	];
	private const EN_DASH = "\u{2013}";

	/**
	 * @param string|null $timeFormat the PHP format of the slot times; the short time of the current culture if null
	 * @param bool $withRoutingProblems the routing is on: the problems of the routes are in the field and in the
	 *     preset of the problems
	 */
	public function __construct(
		private readonly ?string $timeFormat = null,
		private readonly bool $withRoutingProblems = false,
	)
	{
	}

	/**
	 * Default values for stored system presets when routing problems are included ({@see FilterPresetSynchronizer}).
	 *
	 * @return array<string, array<string, list<string>>> preset id => field => values
	 */
	public function presetAdditions(): array
	{
		return $this->withRoutingProblems
			? [self::PRESET_PROBLEMS => [FilterSpec::FIELD_PROBLEM => FilterSpec::ROUTING_PROBLEMS]]
			: [];
	}

	/**
	 * @param array<int, string> $zones zone id => title
	 * @param list<array{from: int, to: int}> $slots minutes from midnight
	 * @return array{
	 *     filterId: string,
	 *     fields: list<FilterField>,
	 *     presets: array<string, FilterPreset>,
	 * }
	 */
	public function build(array $zones, array $slots, int $userId, string $userName): array
	{
		return [
			'filterId' => self::FILTER_ID,
			'fields' => $this->fields($zones, $slots),
			'presets' => $this->presets($userId, $userName),
		];
	}

	/**
	 * @param array<int, string> $zones
	 * @param list<array{from: int, to: int}> $slots
	 * @return list<FilterField>
	 */
	private function fields(array $zones, array $slots): array
	{
		return [
			$this->driverField(),
			$this->listField(
				FilterSpec::FIELD_ZONE,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_ZONE',
				$this->sorted($zones) + [
					FilterSpec::VALUE_OUTSIDE => $this->phrase('STAFFTRACK_DELIVERIES_FILTER_ZONE_OUTSIDE'),
				],
				true,
			),
			$this->listField(
				FilterSpec::FIELD_STEP,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_STATE',
				$this->titles(self::STATE_PHRASES),
				true,
			),
			$this->listField(
				FilterSpec::FIELD_SLOT,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_SLOT',
				$this->slotItems($slots),
				true,
			),
			$this->selectorField(FilterSpec::FIELD_COMPANY, 'STAFFTRACK_DELIVERIES_FILTER_FIELD_COMPANY', 'company'),
			$this->selectorField(FilterSpec::FIELD_CONTACT, 'STAFFTRACK_DELIVERIES_FILTER_FIELD_CONTACT', 'contact'),
			$this->selectorField(FilterSpec::FIELD_DEAL, 'STAFFTRACK_DELIVERIES_FILTER_FIELD_DEAL', 'deal'),
			$this->selectorField(
				FilterSpec::FIELD_RESPONSIBLE,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_RESPONSIBLE',
				'user',
			),
			$this->listField(
				FilterSpec::FIELD_PROBLEM,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_PROBLEM',
				$this->titles(
					$this->withRoutingProblems
						? self::PROBLEM_PHRASES + self::ROUTING_PROBLEM_PHRASES
						: self::PROBLEM_PHRASES,
				),
				true,
			),
			$this->listField(
				FilterSpec::FIELD_ASSIGN_METHOD,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_ASSIGN_METHOD',
				$this->titles(self::ASSIGN_PHRASES),
				false,
			),
			[
				'id' => FilterSpec::FIELD_PRODUCT,
				'name' => $this->phrase('STAFFTRACK_DELIVERIES_FILTER_FIELD_PRODUCT'),
				'type' => 'string',
				'default' => false,
			],
			$this->listField(
				FilterSpec::FIELD_CHECKIN,
				'STAFFTRACK_DELIVERIES_FILTER_FIELD_CHECKIN',
				$this->titles(self::CHECKIN_PHRASES),
				false,
			),
			[
				'id' => FilterSpec::FIELD_UNMARKED,
				'name' => $this->phrase('STAFFTRACK_DELIVERIES_FILTER_FIELD_UNMARKED'),
				'type' => 'list',
				'items' => [FilterSpec::UNMARKED_Y => $this->phrase('STAFFTRACK_DELIVERIES_FILTER_VALUE_UNMARKED')],
				'default' => false,
			],
			[
				'id' => FilterSpec::FIELD_VISIT_DATE,
				'name' => $this->phrase('STAFFTRACK_DELIVERIES_FILTER_FIELD_VISIT_DATE'),
				'type' => 'date',
				'exclude' => array_values(array_diff(DateType::getList(), [DateType::NONE, DateType::RANGE])),
				'default' => false,
			],
		];
	}

	/**
	 * @return array<string, FilterPreset>
	 */
	private function presets(int $userId, string $userName): array
	{
		return [
			self::PRESET_PROBLEMS => $this->preset('STAFFTRACK_DELIVERIES_FILTER_PRESET_PROBLEMS', [
				FilterSpec::FIELD_PROBLEM => [
					FilterSpec::PROBLEM_ADDRESS_NOT_FOUND,
					FilterSpec::PROBLEM_OUTSIDE_ZONES,
					FilterSpec::PROBLEM_NO_DRIVERS,
					FilterSpec::PROBLEM_ACTIVITY_DELETED,
					FilterSpec::PROBLEM_ACTIVITY_CLOSED,
					...($this->withRoutingProblems ? FilterSpec::ROUTING_PROBLEMS : []),
				],
			]),
			self::PRESET_FAILED => $this->preset('STAFFTRACK_DELIVERIES_FILTER_PRESET_FAILED', [
				FilterSpec::FIELD_STEP => [FilterSpec::STEP_FAILED],
			]),
			self::PRESET_MINE => $this->preset('STAFFTRACK_DELIVERIES_FILTER_PRESET_MINE', [
				FilterSpec::FIELD_RESPONSIBLE => [(string)$userId],
				FilterSpec::FIELD_RESPONSIBLE . '_label' => [$userName],
			]),
			self::PRESET_MANUAL => $this->preset('STAFFTRACK_DELIVERIES_FILTER_PRESET_MANUAL', [
				FilterSpec::FIELD_ASSIGN_METHOD => [FilterSpec::ASSIGN_MANUAL],
			]),
		];
	}

	/**
	 * @param array<string, list<string>> $fields
	 * @return FilterPreset
	 */
	private function preset(string $nameCode, array $fields): array
	{
		return ['name' => $this->phrase($nameCode), 'fields' => $fields, 'default' => false];
	}

	/**
	 * @param array<string|int, string> $items
	 * @return FilterField
	 */
	private function listField(string $id, string $nameCode, array $items, bool $default): array
	{
		return [
			'id' => $id,
			'name' => $this->phrase($nameCode),
			'type' => 'list',
			'items' => $items,
			'params' => ['multiple' => 'Y'],
			'default' => $default,
		];
	}

	/**
	 * @return FilterField
	 */
	private function selectorField(string $id, string $nameCode, string $entityId): array
	{
		return [
			'id' => $id,
			'name' => $this->phrase($nameCode),
			'type' => 'entity_selector',
			'params' => [
				'multiple' => 'Y',
				'dialogOptions' => [
					'context' => self::SELECTOR_CONTEXT,
					'entities' => [
						[
							'id' => $entityId,
							'dynamicLoad' => true,
							'dynamicSearch' => true,
							'options' => $entityId === 'user' ? ['inviteEmployeeLink' => false] : [],
						],
					],
				],
			],
			'default' => false,
		];
	}

	/** @return FilterField */
	private function driverField(): array
	{
		$field = $this->selectorField(FilterSpec::FIELD_DRIVER, 'STAFFTRACK_DELIVERIES_FILTER_FIELD_DRIVER', 'user');
		$field['default'] = true;
		$field['params']['dialogOptions']['context'] = 'STAFFTRACK_DELIVERIES_FILTER_DRIVER';
		$field['params']['dialogOptions']['items'] = [[
			'id' => FilterSpec::VALUE_NONE,
			'entityId' => 'stafftrack-deliveries-no-driver',
			'title' => $this->phrase('STAFFTRACK_DELIVERIES_FILTER_DRIVER_NONE'),
			'tabs' => 'recents',
			'saveable' => false,
		]];

		return $field;
	}

	/**
	 * @param array<string, string> $phrases value => full phrase code
	 * @return array<string, string>
	 */
	private function titles(array $phrases): array
	{
		return array_map($this->phrase(...), $phrases);
	}

	/**
	 * @param list<array{from: int, to: int}> $slots
	 * @return array<string, string>
	 */
	private function slotItems(array $slots): array
	{
		$items = [];
		foreach ($slots as $slot)
		{
			$title = $this->time($slot['from']) . self::EN_DASH . $this->time($slot['to']);
			$items[$slot['from'] . '-' . $slot['to']] = $title;
		}

		return $items;
	}

	/**
	 * The wall clock of a day without a shift of time, as the client shows the same minutes.
	 */
	private function time(int $minutes): string
	{
		$timeFormat = $this->timeFormat ?? Context::getCurrent()?->getCulture()?->getShortTimeFormat() ?? 'H:i';

		return FormatDate($timeFormat, mktime(intdiv($minutes, 60), $minutes % 60, 0, 1, 1, 2000));
	}

	/**
	 * @param array<int, string> $items
	 * @return array<int, string> sorted by title
	 */
	private function sorted(array $items): array
	{
		$ids = array_keys($items);
		usort($ids, static function (int $a, int $b) use ($items): int
		{
			return mb_strtolower($items[$a]) <=> mb_strtolower($items[$b]) ?: $a <=> $b;
		});

		$sorted = [];
		foreach ($ids as $id)
		{
			$sorted[$id] = $items[$id];
		}

		return $sorted;
	}

	private function phrase(string $code): string
	{
		return (string)Loc::getMessage($code);
	}
}
