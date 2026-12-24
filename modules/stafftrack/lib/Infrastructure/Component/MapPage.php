<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component;

use Bitrix\Main\UI\Extension;
use Bitrix\UI\Toolbar\Facade\Toolbar;

class MapPage
{
	private const EXTENSION = 'stafftrack.map-page';
	private const BODY_CLASS = 'stafftrack-map-page';
	private const SEARCH_CLASS = 'stafftrack-map-page-search';

	public static function apply(): void
	{
		global $APPLICATION;

		Extension::load([self::EXTENSION]);

		$classes = preg_split(
			'/\s+/',
			(string)$APPLICATION->GetPageProperty('BodyClass', ''),
			-1,
			PREG_SPLIT_NO_EMPTY,
		) ?: [];
		if (in_array(self::BODY_CLASS, $classes, true))
		{
			return;
		}

		$classes[] = self::BODY_CLASS;
		$APPLICATION->SetPageProperty('BodyClass', implode(' ', $classes));
	}

	public static function addSearchPlace(string $containerId, string $class = ''): void
	{
		$htmlId = htmlspecialcharsbx($containerId);
		$htmlClass = htmlspecialcharsbx(trim(self::SEARCH_CLASS . ' ' . $class));

		// @phpstan-ignore method.staticCall (the PHPDoc of the ui Toolbar facade reads static as the return type)
		Toolbar::setFilter('<div id="' . $htmlId . '" class="' . $htmlClass . '" data-testid="' . $htmlId . '"></div>');
		// @phpstan-ignore method.staticCall (the PHPDoc of the ui Toolbar facade reads static as the return type)
		Toolbar::setTitleNoShrink();
	}
}
