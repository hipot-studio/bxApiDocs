<?php

declare(strict_types=1);

namespace Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Item;

use Bitrix\Crm\Activity\Provider\StaffTrack\Visit;
use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Localization\Loc;
use CCrmOwnerType;

/**
 * The item «Visit» of the timeline menu of a deal: it opens the form of a new visit of the module of visits
 * (stafftrack, extension `stafftrack.delivery-visit`).
 *
 * Only in a deal (Р12), when the section of visits is on and has zones (Р64, AC-044) and the user may change the deal
 * (AC-009). Below the tariff of the section the item is locked and opens the slider of the tariff (AC-043).
 */
class StaffTrackVisit extends Item
{
	public const ID = 'stafftrack_visit';

	private const EXTENSION = 'stafftrack.delivery-visit';
	private const STAFFTRACK_VISIT_PROVIDER_CLASS = '\\Bitrix\\StaffTrack\\Public\\Provider\\Delivery\\VisitProvider';

	private ?array $menuState = null;

	public function getId(): string
	{
		return self::ID;
	}

	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_TIMELINE_MENUBAR_STAFFTRACK_VISIT');
	}

	public function isAvailable(): bool
	{
		return $this->getEntityTypeId() === CCrmOwnerType::Deal
			&& $this->getEntityId() > 0
			&& $this->getMenuState()['isAvailable']
			&& $this->canUpdateDeal()
		;
	}

	public function hasTariffRestrictions(): bool
	{
		return $this->getMenuState()['isTariffRestricted'];
	}

	public function prepareSettings(): array
	{
		return [
			'dealId' => $this->getEntityId(),
			'extension' => self::EXTENSION,
			'isTariffRestricted' => $this->hasTariffRestrictions(),
		];
	}

	/**
	 * {@see \Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider::menuState()}; without the module of visits
	 * the item is unavailable.
	 *
	 * @return array{isAvailable: bool, isTariffRestricted: bool}
	 */
	protected function menuState(int $dealId): array
	{
		if (!Visit::isAvailable())
		{
			return ['isAvailable' => false, 'isTariffRestricted' => false];
		}

		$class = self::STAFFTRACK_VISIT_PROVIDER_CLASS;

		return (new $class(Container::getInstance()->getContext()->getUserId()))->menuState($dealId);
	}

	protected function canUpdateDeal(): bool
	{
		return Container::getInstance()
			->getUserPermissions()
			->item()
			->canUpdate(CCrmOwnerType::Deal, $this->getEntityId())
		;
	}

	/**
	 * @return array{isAvailable: bool, isTariffRestricted: bool}
	 */
	private function getMenuState(): array
	{
		if ($this->menuState === null)
		{
			$isDeal = $this->getEntityTypeId() === CCrmOwnerType::Deal && $this->getEntityId() > 0;
			$state = $isDeal ? $this->menuState($this->getEntityId()) : [];
			$this->menuState = [
				'isAvailable' => (bool)($state['isAvailable'] ?? false),
				'isTariffRestricted' => (bool)($state['isTariffRestricted'] ?? false),
			];
		}

		return $this->menuState;
	}
}
