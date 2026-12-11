<?php

namespace Bitrix\Crm\Component\EntityDetails\CardView;

use Bitrix\Crm\Entity\EntityEditorConfig;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\EntityForm\ScopeAccess;
use Bitrix\Crm\Integration\PullManager;
use Bitrix\Crm\Result;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Loader;
use Bitrix\Ui\EntityForm\Scope;
use CUserOptions;

final class TabOrder
{
	public const MAIN_TAB_ID = 'main';

	private const OPTION_SUFFIX = '_tabs';

	/**
	 * @return string[]|null
	 */
	public static function get(ViewKey $view, int $userId): ?array
	{
		$optionName = self::getOptionName($view);
		if ($optionName === null || (!self::isShared($view) && $userId <= 0))
		{
			return null;
		}

		// read as an option of the user since those are cached; shared names never clash with personal ones
		$value = CUserOptions::GetOption(EntityEditorConfig::CATEGORY_NAME, $optionName, null, max($userId, 0));

		return is_array($value) ? self::normalize($value) : null;
	}

	/**
	 * @param string[] $tabIds
	 * @return string[]
	 */
	public static function apply(array $tabIds, ViewKey $view, int $userId): array
	{
		$given = [];
		foreach ($tabIds as $tabId)
		{
			if (is_string($tabId) && $tabId !== '' && !in_array($tabId, $given, true))
			{
				$given[] = $tabId;
			}
		}

		$stored = self::get($view, $userId);
		if ($stored === null)
		{
			return $given;
		}

		$ordered = in_array(self::MAIN_TAB_ID, $given, true) ? [self::MAIN_TAB_ID] : [];
		foreach ($stored as $tabId)
		{
			if (in_array($tabId, $given, true))
			{
				$ordered[] = $tabId;
			}
		}

		return array_merge($ordered, array_values(array_diff($given, $ordered)));
	}

	/**
	 * @param string[] $tabIds
	 */
	public static function set(ViewKey $view, array $tabIds, int $userId): Result
	{
		$optionName = self::getOptionName($view);
		if ($optionName === null || !self::canUpdate($view, $userId))
		{
			return Result::failAccessDenied();
		}

		$isShared = self::isShared($view);
		$isSaved = CUserOptions::SetOption(
			EntityEditorConfig::CATEGORY_NAME,
			$optionName,
			self::normalize($tabIds),
			$isShared,
			$isShared ? 0 : $userId,
		);
		if (!$isSaved)
		{
			return Result::fail();
		}

		// addressed as a change of the layout of the view: a personal view is of its owner only
		PullManager::getInstance()->sendCardViewEvent(
			$view,
			PullManager::CARD_VIEW_KIND_TAB_ORDER,
			$isShared ? null : $userId,
			null,
		);

		return Result::success();
	}

	/**
	 * @param int[]|null $userIds null removes the personal order of all users
	 */
	public static function delete(ViewKey $view, ?array $userIds = null): void
	{
		$optionName = self::getOptionName($view);
		if ($optionName === null)
		{
			return;
		}

		if (self::isShared($view))
		{
			CUserOptions::DeleteOption(EntityEditorConfig::CATEGORY_NAME, $optionName, true, 0);

			return;
		}

		if ($userIds === null)
		{
			CUserOptions::DeleteOptionsByName(EntityEditorConfig::CATEGORY_NAME, $optionName);

			return;
		}

		foreach (array_unique(array_map('intval', $userIds)) as $userId)
		{
			if ($userId > 0)
			{
				CUserOptions::DeleteOption(EntityEditorConfig::CATEGORY_NAME, $optionName, false, $userId);
			}
		}
	}

	private static function canUpdate(ViewKey $view, int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$permissions = Container::getInstance()->getUserPermissions($userId)->entityEditor();
		$viewData = $view->toArray();

		return match ($view->getScope()) {
			EntityEditorConfigScope::COMMON => $permissions->canEditCommonView(
				$viewData['entityTypeId'],
				$viewData['categoryId'],
			),
			EntityEditorConfigScope::PERSONAL => $permissions->canEditPersonalViewForUser($userId),
			EntityEditorConfigScope::CUSTOM => self::canUpdateCustomView($view, $userId),
			default => false,
		};
	}

	private static function canUpdateCustomView(ViewKey $view, int $userId): bool
	{
		if (!Loader::includeModule('ui'))
		{
			return false;
		}

		// the custom view has to be a view of this card: its id names the option of the card
		$scope = Scope::getInstance($userId)->getById($view->getUserScopeId());
		if (
			$scope === null
			|| mb_strtolower((string)$scope['ENTITY_TYPE_ID']) !== mb_strtolower($view->getConfigId())
		)
		{
			return false;
		}

		return ScopeAccess::getInstance('crm', $userId)->canUpdate($view->getUserScopeId());
	}

	private static function getOptionName(ViewKey $view): ?string
	{
		$name = mb_strtolower($view->getConfigId()) . self::OPTION_SUFFIX;

		return match ($view->getScope()) {
			EntityEditorConfigScope::COMMON => $name . '_common',
			EntityEditorConfigScope::CUSTOM => $view->getUserScopeId() > 0
				? $name . '_custom_' . $view->getUserScopeId()
				: null,
			EntityEditorConfigScope::PERSONAL => $name,
			default => null,
		};
	}

	private static function isShared(ViewKey $view): bool
	{
		return $view->getScope() !== EntityEditorConfigScope::PERSONAL;
	}

	/**
	 * @return string[]
	 */
	private static function normalize(array $tabIds): array
	{
		$result = [];
		foreach ($tabIds as $tabId)
		{
			if (
				is_string($tabId)
				&& $tabId !== ''
				&& $tabId !== self::MAIN_TAB_ID
				&& !in_array($tabId, $result, true)
			)
			{
				$result[] = $tabId;
			}
		}

		return $result;
	}
}
