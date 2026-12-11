<?php

namespace Bitrix\Crm\Component\EntityDetails\CardView;

use Bitrix\Crm\Entity\EntityEditorConfig;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\Integration\PullManager;
use Bitrix\Main\Event;
use Bitrix\UI\Form\ConfigurationChangeEvent;

final class ConfigurationChangeHandler
{
	public static function onChange(Event $event): void
	{
		$parameters = $event->getParameters();
		if (($parameters['CATEGORY_NAME'] ?? null) !== EntityEditorConfig::CATEGORY_NAME)
		{
			return;
		}

		$view = ViewKey::fromConfigId((string)($parameters['CONFIG_ID'] ?? ''));
		if ($view === null)
		{
			return;
		}

		$scope = (string)($parameters['SCOPE'] ?? '');
		if (!EntityEditorConfigScope::isDefined($scope))
		{
			return;
		}

		$view = $view->withScope($scope, (int)($parameters['USER_SCOPE_ID'] ?? 0));
		$userIds = is_array($parameters['USER_IDS'] ?? null) ? $parameters['USER_IDS'] : null;
		$eventId = is_string($parameters['EVENT_ID'] ?? null) ? $parameters['EVENT_ID'] : null;

		if (($parameters['KIND'] ?? null) === ConfigurationChangeEvent::KIND_RESET)
		{
			// a reset view drops its order of the tabs as well
			TabOrder::delete($view, $userIds);
		}

		match ($parameters['KIND'] ?? null) {
			ConfigurationChangeEvent::KIND_LAYOUT => self::sendLayout($view, $userIds, $eventId),
			ConfigurationChangeEvent::KIND_ASSIGNMENT => self::sendAssignment($view, $userIds, $eventId),
			ConfigurationChangeEvent::KIND_RESET => self::sendReset($view, $userIds, $eventId),
			default => null,
		};
	}

	private static function sendLayout(ViewKey $view, ?array $userIds, ?string $eventId): void
	{
		if ($view->getScope() === EntityEditorConfigScope::PERSONAL && $userIds !== null)
		{
			self::sendToEach($view, PullManager::CARD_VIEW_KIND_LAYOUT, $userIds, $eventId);

			return;
		}

		// common, custom and a personal view rewritten for all users have no single owner
		self::pullManager()->sendCardViewEvent($view, PullManager::CARD_VIEW_KIND_LAYOUT, null, $eventId);
	}

	private static function sendAssignment(ViewKey $view, ?array $userIds, ?string $eventId): void
	{
		if ($userIds === null)
		{
			self::pullManager()->sendCardViewEvent($view, PullManager::CARD_VIEW_KIND_ASSIGNMENT, null, $eventId);

			return;
		}

		self::sendToEach($view, PullManager::CARD_VIEW_KIND_ASSIGNMENT, $userIds, $eventId);
	}

	private static function sendReset(ViewKey $view, ?array $userIds, ?string $eventId): void
	{
		if ($view->getScope() === EntityEditorConfigScope::COMMON)
		{
			self::pullManager()->sendCardViewEvent($view, PullManager::CARD_VIEW_KIND_LAYOUT, null, $eventId);

			return;
		}

		if ($userIds === null)
		{
			// a reset for all users drops the personal views and the chosen scopes: everyone falls back to common
			$commonView = $view->withScope(EntityEditorConfigScope::COMMON, 0);
			self::pullManager()->sendCardViewEvent($commonView, PullManager::CARD_VIEW_KIND_ASSIGNMENT, null, $eventId);

			return;
		}

		$personalView = $view->withScope(EntityEditorConfigScope::PERSONAL, 0);
		self::sendToEach($personalView, PullManager::CARD_VIEW_KIND_ASSIGNMENT, $userIds, $eventId);
	}

	private static function sendToEach(ViewKey $view, string $kind, array $userIds, ?string $eventId): void
	{
		foreach (array_unique(array_map('intval', $userIds)) as $userId)
		{
			if ($userId > 0)
			{
				self::pullManager()->sendCardViewEvent($view, $kind, $userId, $eventId);
			}
		}
	}

	private static function pullManager(): PullManager
	{
		return PullManager::getInstance();
	}
}
