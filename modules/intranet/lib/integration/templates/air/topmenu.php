<?php

namespace Bitrix\Intranet\Integration\Templates\Air;

class TopMenu
{
	public static function convertFromFileMenu(array $menuItems): array
	{
		$parents = [];
		$items = [];
		foreach ($menuItems as $item)
		{
			$menuItem = [
				'TEXT' => $item['TEXT'],
				'URL' => $item["PARAMS"]["real_link"] ?? ($item["LINK"] ?? ''),
				'ID' => $item['PARAMS']['menu_item_id'] ?? crc32($item["LINK"]),
				'COUNTER' => isset($item['PARAMS']['counter_num']) && (int)$item['PARAMS']['counter_num']
					? (int)$item['PARAMS']['counter_num'] : '',
				'COUNTER_ID' => $item['PARAMS']['counter_id'] ?? '',
				'IS_ACTIVE' => $item['SELECTED'] ?? false,
				'IS_LOCKED' => isset($item['PARAMS']['is_locked']) && $item['PARAMS']['is_locked'] === true,
				'IS_NEW' => isset($item['PARAMS']['is_new']) && $item['PARAMS']['is_new'] === true,
				'SUPER_TITLE' => isset($item['PARAMS']['super_title']) && is_array($item['PARAMS']['super_title'])
					? $item['PARAMS']['super_title'] : '',
				'ON_CLICK' => isset($item['PARAMS']['onclick']) && is_string($item['PARAMS']['onclick'])
					? $item['PARAMS']['onclick'] : '',
				'SUB_LINK' => self::convertSubLink($item['PARAMS'] ?? []),
				'CLASS' => $item['PARAMS']['class'] ?? '',
				'IS_DISABLED' => $item['PARAMS']['is_disabled'] ?? false,
				'IS_DELIMITER' => $item['PARAMS']['is_delimiter'] ?? false,
				'PERMISSION' => $item['PERMISSION'] ?? 'X',
				'KEEP_URL_WITH_MENU' => isset($item['PARAMS']['keep_url_with_menu'])
					&& $item['PARAMS']['keep_url_with_menu'] === true,
				// 'CLASS_SUBMENU_ITEM',
			];

			if (isset($item['PARAMS']['action']) && is_array($item['PARAMS']['action']))
			{
				if (isset($item['PARAMS']['action']['ID']) && $item['PARAMS']['action']['ID'] == 'CREATE')
				{
					$menuItem['SUB_LINK'] = [
						//'CLASS' => 'crm-menu-plus-btn',
						'URL' => $item['PARAMS']['action']['URL'],
					];
				}
			}

			if (isset($item['PARAMS']['sub_menu']) && is_array($item['PARAMS']['sub_menu']))
			{
				$menuItem['ITEMS'] = $item['PARAMS']['sub_menu'];
			}

			$index = $item['DEPTH_LEVEL'] - 1;
			if (isset($parents[$index]))
			{
				if (!isset($parents[$index]['ITEMS']))
				{
					$parents[$index]['ITEMS'] = [];
				}

				if ($menuItem['IS_ACTIVE'])
				{
					for ($i = $index; $i >= 1; $i--)
					{
						$parents[$i]['IS_ACTIVE'] = true;
					}
				}

				$parents[$index]['ITEMS'][] = $menuItem;

				$parents[$item['DEPTH_LEVEL']] = &$parents[$index]['ITEMS'][count($parents[$index]['ITEMS']) - 1];
			}
			else
			{
				$items[] = $menuItem;
				$parents[$item['DEPTH_LEVEL']] = &$items[count($items) - 1];
			}
		}

		return $items;
	}

	/**
	 * Converts file menu params into the SUB_LINK of a main.interface.buttons item.
	 *
	 * @param array $params File menu item params with lower case keys.
	 */
	public static function convertSubLink(array $params): string|array
	{
		$onClick = $params['sub_link_onclick'] ?? null;
		if (empty($params['sub_link']) && is_string($onClick) && $onClick !== '')
		{
			return [
				'URL' => '',
				'ON_CLICK' => $onClick,
			];
		}

		return $params['sub_link'] ?? '';
	}
}
