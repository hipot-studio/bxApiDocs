<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Crm\Copilot\Pipeline\StepContext;
use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;

final class AccessGuard
{
	public const ENTRY_TIMELINE = 'timeline';
	public const ENTRY_ASSESSMENT = 'assessment';

	public function canRead(StepContext $context): bool
	{
		$container = Container::getInstance();
		$userId = $context->getUserId();
		if ($userId <= 0 || $userId !== $container->getContext()->getUserId())
		{
			return false;
		}
		$source = self::sourceOwner($context);
		$originalId = self::originalActivityId($context);
		$permissions = $container->getUserPermissions($userId);
		if (
			$source === null
			|| !$permissions->item()->canReadItemIdentifier($source)
			|| !$permissions->activity()->canRead($originalId)
			|| !$permissions->activity()->canRead($context->getActivityId())
		)
		{
			return false;
		}
		$factory = $container->getFactory($source->getEntityTypeId());
		if ($factory === null || !self::ownerExists($factory, $source->getEntityId()))
		{
			return false;
		}
		foreach (array_unique([$originalId, $context->getActivityId()]) as $activityId)
		{
			if (!is_array($container->getActivityBroker()->getById($activityId)))
			{
				return false;
			}
			$bound = false;
			foreach ((array)\CCrmActivity::GetBindings($activityId) as $binding)
			{
				if (
					(int)$binding['OWNER_TYPE_ID'] === $source->getEntityTypeId()
					&& (int)$binding['OWNER_ID'] === $source->getEntityId()
				)
				{
					$bound = true;
					break;
				}
			}
			if (!$bound)
			{
				return false;
			}
		}

		return true;
	}

	public function canEdit(StepContext $context, string $entryKind): bool
	{
		if (!in_array($entryKind, [self::ENTRY_TIMELINE, self::ENTRY_ASSESSMENT], true))
		{
			return false;
		}
		$target = $context->getManualTarget();

		return $target !== null && \CCrmActivity::CheckUpdatePermission(
			$target->getEntityTypeId(),
			$target->getEntityId(),
			Container::getInstance()->getUserPermissions($context->getUserId())->getCrmPermissions(),
		);
	}

	public function reasons(StepContext $context, string $entryKind, LaunchPlan $plan): array
	{
		$reasons = [];
		if (!$this->canEdit($context, $entryKind))
		{
			$reasons[] = Availability::EDIT_DENIED;
		}
		if (!$plan->supported)
		{
			$reasons[] = Availability::UNSUPPORTED;
		}
		$ready = AIManager::isAvailable() && AIManager::isAiCallProcessingEnabled();
		if (!$ready)
		{
			$reasons[] = Availability::DISABLED;
		}
		else
		{
			foreach ($plan->requiredPermissions as $permission)
			{
				if (!$plan->settings['permissions'][$permission])
				{
					$reasons[] = Availability::SCENARIO_DISABLED;
				}
			}
			if (
				in_array('TRANSCRIBE', $plan->requiredPermissions, true)
				&& (!$plan->settings['audioEngineConfigured'] || !AIManager::isEngineAvailable('audio'))
			)
			{
				$reasons[] = Availability::DISABLED;
			}
		}
		$fillFieldsDisabled = in_array('FILL_FIELDS', $plan->requiredPermissions, true)
			&& !$plan->settings['fillFieldsEntityAllowed']
		;
		$scenarioDisabled = !$plan->settings['scenarioEnabled']
			|| $fillFieldsDisabled
			|| (
				$plan->requestedScenario === Scenario::FULL_SCENARIO
				&& !Scenario::isManualFullScenarioAvailable($context->getActivityProvider())
			)
		;
		if ($ready && $plan->supported && $scenarioDisabled)
		{
			$reasons[] = Availability::SCENARIO_DISABLED;
		}

		return array_values(array_unique($reasons));
	}

	public static function sourceOwner(StepContext $context): ?ItemIdentifier
	{
		$typeId = (int)$context->getExtra('sourceOwnerTypeId', 0);
		$id = (int)$context->getExtra('sourceOwnerId', 0);
		if ($typeId > 0 && $id > 0)
		{
			return ItemIdentifier::createByParams($typeId, $id);
		}

		return $context->getManualTarget();
	}

	/**
	 * Asks the storage of the owner rather than the factory: the order factory works with no items and throws
	 * on getItem().
	 */
	private static function ownerExists(Factory $factory, int $ownerId): bool
	{
		return $factory->getDataClass()::getRow([
			'select' => [Item::FIELD_NAME_ID],
			'filter' => ['=' . Item::FIELD_NAME_ID => $ownerId],
		]) !== null;
	}

	public static function originalActivityId(StepContext $context): int
	{
		return (int)$context->getExtra('originalActivityId', $context->getActivityId());
	}
}
