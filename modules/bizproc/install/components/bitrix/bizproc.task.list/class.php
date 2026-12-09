<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Internal\Config\AirDesignFeature;

/**
 * The list itself is built by component.php, which the engine includes from the inherited executeComponent().
 */
class BizprocTaskListComponent extends CBitrixComponent
{
	private const PERSONAL_PAGE_HOST = 'bitrix:socialnetwork_user';

	private const AIR_DESIGN_HOSTS = [
		self::PERSONAL_PAGE_HOST,
		'bitrix:socialnetwork_group',
		'bitrix:rpa.task.list',
	];

	/**
	 * Whether the list is embedded in the personal page.
	 */
	public function isPersonalPageHost(): bool
	{
		return $this->getParent()?->getName() === self::PERSONAL_PAGE_HOST;
	}

	/**
	 * The Air view is for the personal page, group and RPA hosts only; the same list embedded by any other
	 * parent keeps the legacy one. The grid reloads through the same chain of parents, so its answer stays the same.
	 */
	public function resolveAirDesign(): bool
	{
		if (!in_array($this->getParent()?->getName(), self::AIR_DESIGN_HOSTS, true))
		{
			return false;
		}

		return AirDesignFeature::isEnabled();
	}
}
