<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Public\Menu;

use Bitrix\CrmMobile\Public\Feature\MyActivitiesFlag;
use Bitrix\Main\Config\Feature;

/**
 * Entry point of the "My activities" item of the mobile menu.
 */
final class MyActivitiesMenuItem
{
	private const COMPONENT_NAME = 'crm:crm.my.activities';

	/**
	 * Returns the JS handler that opens the JN section, or null while the legacy webview is in use.
	 */
	public static function getOnClick(string $title): ?string
	{
		if (!Feature::isEnabled(MyActivitiesFlag::class))
		{
			return null;
		}

		$componentName = self::COMPONENT_NAME;
		$titleJs = \CUtil::JSEscape($title);

		return <<<JS
			ComponentHelper.openLayout({
				name: '{$componentName}',
				canOpenInDefault: true,
				widgetParams: {
					titleParams: {
						text: '{$titleJs}',
						type: 'section',
					},
				},
			});
		JS;
	}
}
