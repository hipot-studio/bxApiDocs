<?php

namespace Bitrix\Crm\Component\EntityList\NearestActivity\FrontIntegration;

use Bitrix\Crm\Activity\ToDo\ActionMenuSettings\ActionMenuSettingsProvider;
use Bitrix\Crm\Activity\ToDo\CalendarSettings\CalendarSettingsProvider;
use Bitrix\Crm\Activity\ToDo\ColorSettings\ColorSettingsProvider;
use Bitrix\Crm\Activity\TodoPingSettingsProvider;
use Bitrix\Crm\ItemIdentifier;
use CCrmViewHelper;
use CUtil;

abstract class FrontIntegration
{
	private bool $allowEdit;

	public function __construct(bool $allowEdit)
	{
		$this->allowEdit = $allowEdit;
	}

	public static function make(bool $isItemListMode, bool $allowEdit): self
	{
		if ($isItemListMode)
		{
			return new ItemListFrontendIntegration($allowEdit);
		}

		return new CommonFrontIntegration($allowEdit);
	}

	abstract public function onClickViewHandler(string $preparedGridId, int $activityId): string;

	abstract public function onClickAddHandler(
		string $preparedGridId,
		int $activityId,
		ItemIdentifier $itemIdentifier,
		array $analyticsContext = [],
	): string;

	abstract public function isActivityViewSupport(array $activity): bool;

	public function getSubject(array $activity): string
	{
		if (isset($activity['PROVIDER_ID']))
		{
			$provider = \CCrmActivity::GetProviderById($activity['PROVIDER_ID']);
			if ($provider)
			{
				return $provider::getActivityTitle(array_merge($activity, ['COMPLETED' => 'N']));
			}
		}

		return '';
	}

	protected function getAllowEdit(): bool
	{
		return $this->allowEdit;
	}

	protected function getSettings(ItemIdentifier $itemIdentifier): string
	{
		$pingSettings = $this->getPingSettings($itemIdentifier);
		$calendarSettings = $this->calendarSettings();
		$colorSettings = $this->colorSettings();
		$actionMenuSettings = (new ActionMenuSettingsProvider($itemIdentifier->getEntityTypeId()))
			->fetchForJsComponent()
		;

		return CUtil::PhpToJSObject([
			'pingSettings' => $pingSettings,
			'calendarSettings' => $calendarSettings,
			'colorSettings' => $colorSettings,
			'actionMenuSettings' => $actionMenuSettings,
		]);
	}

	protected function getAnalytics(array $analyticsContext): string
	{
		return CUtil::PhpToJSObject([
			'c_section' => $this->getAnalyticsValue($analyticsContext, 'c_section'),
			'c_sub_section' => $this->getAnalyticsValue($analyticsContext, 'c_sub_section'),
		]);
	}

	/**
	 * The value is embedded into an inline onclick attribute, so anything but a plain analytics code is dropped.
	 */
	private function getAnalyticsValue(array $analyticsContext, string $key): string
	{
		$value = $analyticsContext[$key] ?? '';

		return is_string($value) && preg_match('/^[a-z0-9_]+$/i', $value) ? $value : '';
	}

	protected function getPingSettings(ItemIdentifier $itemIdentifier): array
	{
		return (new TodoPingSettingsProvider(
			$itemIdentifier->getEntityTypeId(),
			$itemIdentifier->getCategoryId() ?? 0,
		))->fetchForJsComponent();
	}

	protected function colorSettings(): ?array
	{
		return (new ColorSettingsProvider())->fetchForJsComponent();
	}

	protected function calendarSettings(): array
	{
		return (new CalendarSettingsProvider())->fetchForJsComponent();
	}

	protected  function getCurrentUserInfo(): string
	{
		return CUtil::PhpToJSObject(
			CCrmViewHelper::getUserInfo(true, false)
		);
	}
}
