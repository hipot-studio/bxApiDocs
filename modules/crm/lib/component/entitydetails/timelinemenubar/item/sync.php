<?php

namespace Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Item;

use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Item;
use Bitrix\Crm\Item as CrmItem;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Sync\SyncAvailability;
use Bitrix\Crm\V2\Internal\Service\Activity\Sync\SyncCreationService;
use Bitrix\Crm\V2\Internal\Service\Activity\Sync\SyncOpenActivityReader;
use Bitrix\Main\Localization\Loc;

class Sync extends Item
{
	private ?SyncAvailability $syncAvailability = null;

	public function getId(): string
	{
		return 'sync';
	}

	public function getName(): string
	{
		return Loc::getMessage('CRM_TIMELINE_SYNC_TITLE');
	}

	public function isNew(): bool
	{
		return true;
	}

	public function isAvailable(): bool
	{
		if (!in_array($this->getEntityTypeId(), SyncAvailability::SUPPORTED_ENTITY_TYPE_IDS, true))
		{
			return false;
		}

		return $this->isFeatureEnabled()
			&& $this->isCallModuleInstalled()
			&& $this->isSyncPresetEnabled()
		;
	}

	protected function isFeatureEnabled(): bool
	{
		return $this->getSyncAvailability()->isFeatureEnabled();
	}

	protected function isCallModuleInstalled(): bool
	{
		return $this->getSyncAvailability()->isCallModuleAvailable();
	}

	protected function isSyncPresetEnabled(): bool
	{
		return $this->getSyncAvailability()->isSyncPresetEnabled();
	}

	protected function prepareSettings(): array
	{
		$owner = $this->getOwnerItem();
		if (!$owner)
		{
			return [
				'entityTitle' => '',
				'defaultTitle' => '',
				'openSync' => null,
			];
		}

		return [
			'entityTitle' => (string)$owner->getHeading(),
			'defaultTitle' => (new SyncCreationService())->getDefaultTitle($owner),
			'openSync' => $this->getOpenActivityReader()->findLatest(
				$this->getEntityTypeId(),
				$this->getEntityId(),
				Container::getInstance()->getContext()->getUserId(),
			),
		];
	}

	protected function getOwnerItem(): ?CrmItem
	{
		if ($this->getEntityId() <= 0)
		{
			return null;
		}

		return Container::getInstance()
			->getFactory($this->getEntityTypeId())
			?->getItem($this->getEntityId(), [CrmItem::FIELD_NAME_ID, CrmItem::FIELD_NAME_TITLE])
		;
	}

	protected function getOpenActivityReader(): SyncOpenActivityReader
	{
		return new SyncOpenActivityReader();
	}

	private function getSyncAvailability(): SyncAvailability
	{
		$this->syncAvailability ??= new SyncAvailability();

		return $this->syncAvailability;
	}
}
