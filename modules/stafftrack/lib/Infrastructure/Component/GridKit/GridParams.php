<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component\GridKit;

final class GridParams
{
	/**
	 * @param list<array<string, mixed>> $columns
	 * @param list<array<string, mixed>> $rows
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	public static function feed(
		string $gridId,
		array $columns,
		array $rows,
		Feed $feed,
		bool $hasNext,
		array $extra = [],
	): array
	{
		$params = array_replace(
			[
				'GRID_ID' => $gridId,
				'COLUMNS' => $columns,
				'ROWS' => $rows,
				'SHOW_ROW_CHECKBOXES' => true,
				'SHOW_CHECK_ALL_CHECKBOXES' => false,
				'SHOW_ROW_ACTIONS_MENU' => true,
				'SHOW_GRID_SETTINGS_MENU' => true,
				'SHOW_ACTION_PANEL' => false,
				'SHOW_NAVIGATION_PANEL' => false,
				'SHOW_PAGINATION' => false,
				'SHOW_PAGESIZE' => false,
				'SHOW_SELECTED_COUNTER' => false,
				'SHOW_TOTAL_COUNTER' => false,
				'SHOW_MORE_BUTTON' => true,
				'ENABLE_NEXT_PAGE' => $hasNext,
				'NAV_PARAM_NAME' => $feed->getNavParamName(),
				'CURRENT_PAGE' => $feed->getPage(),
				'ALLOW_COLUMNS_SORT' => true,
				'ALLOW_SORT' => true,
				'ALLOW_COLUMNS_RESIZE' => false,
				'AJAX_MODE' => 'Y',
				'AJAX_OPTION_JUMP' => 'N',
				'AJAX_OPTION_HISTORY' => 'N',
			],
			$extra,
		);

		unset($params['ACTION_PANEL'], $params['TOP_ACTION_PANEL_RENDER_TO']);

		return $params;
	}
}
