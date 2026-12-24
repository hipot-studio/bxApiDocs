<?php

namespace Bitrix\StaffTrack\Access\Rule;

use Bitrix\Main\Access\AccessibleController;
use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Access\Rule\AbstractRule;
use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Access\OfficeStewardship;

/**
 * The verdict behind the office write actions: the caller belongs to the circle of custody, or is the
 * office manager of the office asked about. Without an office only the circle passes. The rules of the
 * edit and the removal stay empty - the factory of the core finds them by the name of the action.
 */
abstract class AbstractOfficeRule extends AbstractRule
{
	private ?OfficeCustody $officeCustody;
	private ?OfficeStewardship $officeStewardship;

	public function __construct(
		AccessibleController $controller,
		?OfficeCustody $officeCustody = null,
		?OfficeStewardship $officeStewardship = null,
	)
	{
		parent::__construct($controller);

		$this->officeCustody = $officeCustody;
		$this->officeStewardship = $officeStewardship;
	}

	public function execute(?AccessibleItem $item = null, mixed $params = null): bool
	{
		$userId = $this->user->getUserId();

		return $this->getOfficeCustody()->isMember($userId)
			|| $this->getOfficeStewardship()->isManagerOf($userId, (int)$item?->getId())
		;
	}

	/**
	 * The factory of the core builds a rule from the controller alone, so the predicate shared within the
	 * request is taken here when the caller handed none in.
	 */
	protected function getOfficeCustody(): OfficeCustody
	{
		return $this->officeCustody ??= OfficeCustody::getInstance();
	}

	protected function getOfficeStewardship(): OfficeStewardship
	{
		return $this->officeStewardship ??= OfficeStewardship::getInstance();
	}
}
