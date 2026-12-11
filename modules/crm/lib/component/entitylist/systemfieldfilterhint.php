<?php

namespace Bitrix\Crm\Component\EntityList;

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

/**
 * The hint telling the reader that the filter they applied went without some of its conditions: the ones over
 * the fields hidden from them by the settings of the visibility of the fields. The conditions are still not
 * applied, and the hint names neither the field nor the value - the reader may not know them.
 *
 * A grid of a list reloads itself through the ajax mode of its own component: such a response carries the
 * output of the grid only, so a script put next to the grid is not in it. The event of the ajax response of
 * main puts the script in front of that output, and the grid runs the scripts of its response. The page itself
 * carries the same script, so the hint appears both on opening the list and on applying the filter - and only
 * then: the grid reloaded by paging, sorting or an inline edit keeps quiet, as the kanban does.
 *
 * A portal in a language without the phrase shows no hint at all rather than an empty notification.
 */
final class SystemFieldFilterHint
{
	private const NOTIFICATION_ID = 'crm-system-field-filter-conditions-dropped';

	public static function getText(): string
	{
		Loc::loadMessages(__FILE__);

		return (string)Loc::getMessage('CRM_SYSTEM_FIELD_FILTER_CONDITIONS_DROPPED');
	}

	/**
	 * Called by a template of a list before its grid: the output of the template in front of the grid is
	 * dropped by the ajax mode of the grid, the handler of the response stays.
	 */
	public static function show(bool $isAnyConditionDropped): void
	{
		if (!$isAnyConditionDropped || self::getText() === '')
		{
			return;
		}

		$script = self::getScript();

		echo $script;

		if (self::isFilterBeingApplied())
		{
			EventManager::getInstance()->addEventHandlerCompatible(
				'main',
				'onAfterAjaxResponse',
				static fn (): string => $script,
			);
		}
	}

	/** The filter reloads the grid with this flag when it is applied; paging and sorting do not send it. */
	private static function isFilterBeingApplied(): bool
	{
		return Application::getInstance()->getContext()->getRequest()->getPost('apply_filter') === 'Y';
	}

	private static function getScript(): string
	{
		$options = Json::encode([
			'id' => self::NOTIFICATION_ID,
			'content' => htmlspecialcharsbx(self::getText()),
			'autoHideDelay' => 5000,
		]);

		return '<script>BX.ready(function(){'
			. 'BX.Runtime.loadExtension("ui.notification").then(function(){'
			. 'BX.UI.Notification.Center.notify(' . $options . ');'
			. '});'
			. '});</script>'
		;
	}
}
