<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation;

use Bitrix\Main\Localization\Loc;
use InvalidArgumentException;

Loc::loadMessages(__FILE__);

/** @internal */
class NavigationItemTitleProvider
{
	private const MESSAGE_PREFIX = 'CRM_NAVIGATION_ITEM_';

	public function get(string $navigationId): NavigationMetadata
	{
		if (preg_match('/^[a-z0-9-]+$/D', $navigationId) !== 1)
		{
			throw new InvalidArgumentException("Navigation item ID is invalid: '{$navigationId}'.");
		}

		$suffix = strtoupper(str_replace('-', '_', $navigationId));
		$title = Loc::getMessage(self::MESSAGE_PREFIX . 'TITLE_' . $suffix);
		if (!is_string($title) || $title === '')
		{
			throw new InvalidArgumentException("Localization for navigation item '{$navigationId}' is missing.");
		}

		return NavigationMetadata::fromSources(
			$title,
			'',
			Loc::getMessage(self::MESSAGE_PREFIX . 'NOTE_' . $suffix),
			Loc::getMessage(self::MESSAGE_PREFIX . 'DESCRIPTION_' . $suffix),
		);
	}
}
