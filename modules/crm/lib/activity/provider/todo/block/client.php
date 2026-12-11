<?php

namespace Bitrix\Crm\Activity\Provider\ToDo\Block;

use Bitrix\Crm\Activity\Entity\BaseActivity;
use Bitrix\Crm\Activity\Provider\ToDo\OptionallyConfigurable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Item\CardReader;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;

final class Client extends Base
{
	public const TYPE_NAME = 'client';

	/** @var array<string, bool> */
	private array $closedClients = [];

	/** @var list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>|null */
	private ?array $recordsOfActivity = null;

	private ?LegacyHistoryGuard $guard = null;

	public function prepareEntity(OptionallyConfigurable $entity, bool $skipActiveSectionCheck = false): void
	{
		$selectedClients = $this->blockData['selectedClients'] ?? [];
		if (empty($selectedClients))
		{
			return;
		}

		$fields = [
			'COMMUNICATIONS' => [],
			'UF_CRM_CAL_EVENT' => [],
		];

		$settings = $fields['SETTINGS'] ?? [];
		$settings['CLIENTS'] = [];

		$userPermissions = Container::getInstance()->getUserPermissions();

		foreach ($selectedClients as $client)
		{
			$entityId = (int)$client['entityId'];
			$entityTypeId = $client['entityTypeId'];

			if (
				!$userPermissions->item()->canRead($entityTypeId, $entityId)
				|| $this->isClientClosedToTheUser((int)$entityTypeId, $entityId)
			)
			{
				continue;
			}

			$settings['CLIENTS'][] = [
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_ID' => $entityId,
			];

			$fields['COMMUNICATIONS'][] = [
				'ID' => 0,
				'TYPE' => '',
				'VALUE' => '',
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_ID' => $entityId,
			];

			$entityTypeName = \CCrmOwnerTypeAbbr::ResolveByTypeID($entityTypeId);
			$fields['UF_CRM_CAL_EVENT'][] = $entityTypeName . '_' . $entityId;
		}

		// The clients closed to the user were not in the form, so the form cannot have removed them.
		foreach ($this->clientsClosedToTheUser() as $client)
		{
			$settings['CLIENTS'][] = $client;
			$fields['COMMUNICATIONS'][] = ['ID' => 0, 'TYPE' => '', 'VALUE' => ''] + $client;
			$fields['UF_CRM_CAL_EVENT'][] =
				\CCrmOwnerTypeAbbr::ResolveByTypeID($client['ENTITY_TYPE_ID']) . '_' . $client['ENTITY_ID']
			;
		}

		$fields['SETTINGS'] = $settings;

		$entity->appendAdditionalFields($fields);
	}

	/**
	 * The clients of the stored activity closed to the user stay among the clients a form writes, whatever the
	 * form sent of this block - nothing at all as well: it showed him none of them. The communications are
	 * completed only when the write replaces them. A write that brings neither settings nor a color keeps the
	 * stored settings whole, the closed clients among them.
	 */
	public function keepClientsClosedToTheUser(OptionallyConfigurable $entity): void
	{
		$fields = $entity->getAdditionalFields();
		if (!isset($fields['SETTINGS']) && !($entity instanceof BaseActivity && $entity->getColorId()))
		{
			return;
		}

		$closedClients = $this->clientsClosedToTheUser();
		if ($closedClients === [])
		{
			return;
		}

		$settings = is_array($fields['SETTINGS'] ?? null) ? $fields['SETTINGS'] : [];
		$clients = is_array($settings['CLIENTS'] ?? null) ? $settings['CLIENTS'] : [];
		$written = [];
		foreach ($clients as $client)
		{
			$written[(int)($client['ENTITY_TYPE_ID'] ?? 0) . '|' . (int)($client['ENTITY_ID'] ?? 0)] = true;
		}

		foreach ($closedClients as $client)
		{
			if (isset($written[$client['ENTITY_TYPE_ID'] . '|' . $client['ENTITY_ID']]))
			{
				continue;
			}

			$clients[] = $client;
			if (is_array($fields['COMMUNICATIONS'] ?? null))
			{
				$fields['COMMUNICATIONS'][] = ['ID' => 0, 'TYPE' => '', 'VALUE' => ''] + $client;
			}
			if (is_array($fields['UF_CRM_CAL_EVENT'] ?? null))
			{
				$fields['UF_CRM_CAL_EVENT'][] =
					\CCrmOwnerTypeAbbr::ResolveByTypeID($client['ENTITY_TYPE_ID']) . '_' . $client['ENTITY_ID']
				;
			}
		}

		$settings['CLIENTS'] = $clients;
		$fields['SETTINGS'] = $settings;
		$entity->setAdditionalFields($fields);
	}

	public function fetchSettings(): array
	{
		$items = $this->activityData['settings']['CLIENTS'] ?? null;

		$result = [];

		if (empty($items))
		{
			return $result;
		}

		$hasAvailableClients = false;
		$clients = [];
		foreach ($items as $item)
		{
			$entityTypeId = (int)$item['ENTITY_TYPE_ID'];
			$entityId = (int)$item['ENTITY_ID'];
			if ($this->isClientClosedToTheUser($entityTypeId, $entityId))
			{
				continue;
			}

			$isAvailable = (
				$entityTypeId === \CCrmOwnerType::Contact
				|| $entityTypeId === \CCrmOwnerType::Company
			);

			$clients[] = [
				'entityId' => $entityId,
				'entityTypeId' => $entityTypeId,
				'isAvailable' => $isAvailable,
			];

			if ($isAvailable)
			{
				$hasAvailableClients = true;
			}
		}

		if (!empty($clients))
		{
			$result['clients'] = $clients;
			$result['active'] = $hasAvailableClients;
		}

		return $result;
	}

	/**
	 * The clients of the stored activity whose type is closed to the user in the owner of the activity.
	 *
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private function clientsClosedToTheUser(): array
	{
		$clients = [];
		$stored = $this->activityData['settings']['CLIENTS'] ?? null;
		foreach (is_array($stored) ? $stored : [] as $client)
		{
			$entityTypeId = (int)($client['ENTITY_TYPE_ID'] ?? 0);
			$entityId = (int)($client['ENTITY_ID'] ?? 0);
			if ($entityId > 0 && $this->isClientClosedToTheUser($entityTypeId, $entityId))
			{
				$clients[] = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $entityId];
			}
		}

		return $clients;
	}

	/**
	 * A client is closed to the user when its field is closed in any record the activity is bound to, the way
	 * the timeline cuts it. The record the form was opened for is no hidden client of its own form.
	 */
	private function isClientClosedToTheUser(int $clientTypeId, int $clientId): bool
	{
		$key = $clientTypeId . '|' . $clientId;
		if (!isset($this->closedClients[$key]))
		{
			$this->guard ??= new LegacyHistoryGuard();
			$readerId = (int)Container::getInstance()->getContext()->getUserId();
			$owner = [
				'ENTITY_TYPE_ID' => (int)($this->activityData['ownerTypeId'] ?? 0),
				'ENTITY_ID' => (int)($this->activityData['ownerId'] ?? 0),
			];
			$this->closedClients[$key] = $this->guard->isClientClosedInSomeRecord(
				[$owner, ...$this->recordsOfActivity($readerId)],
				$clientTypeId,
				$clientId,
				$readerId,
				[$owner],
			);
		}

		return $this->closedClients[$key];
	}

	/**
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private function recordsOfActivity(int $readerId): array
	{
		if ($this->recordsOfActivity !== null)
		{
			return $this->recordsOfActivity;
		}

		$this->recordsOfActivity = [];
		$activityId = (int)($this->activityData['id'] ?? 0);
		if ($activityId > 0 && $this->guard?->mayCloseAnythingTo($readerId))
		{
			$this->recordsOfActivity = CardReader::recordsOfActivities([$activityId])[$activityId] ?? [];
		}

		return $this->recordsOfActivity;
	}
}
