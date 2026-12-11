<?php

namespace Bitrix\Crm\Component\EntityList\ParentField;

use CBitrixComponent;

/**
 * Whether the main.ui.grid component passes header categories of the column settings popup to its template.
 */
final class GridHeaderCategoriesSupport
{
	private const GRID_CLASS_NAME = 'CMainUIGrid';

	private static ?bool $isSupported = null;

	public static function isSupported(): bool
	{
		if (self::$isSupported === null)
		{
			self::$isSupported = self::detect();
		}

		return self::$isSupported;
	}

	private static function detect(): bool
	{
		if (!class_exists(self::GRID_CLASS_NAME))
		{
			CBitrixComponent::includeComponentClass('bitrix:main.ui.grid');
		}

		if (!class_exists(self::GRID_CLASS_NAME))
		{
			return false;
		}

		return method_exists(self::GRID_CLASS_NAME, 'prepareHeaderCategories');
	}
}
