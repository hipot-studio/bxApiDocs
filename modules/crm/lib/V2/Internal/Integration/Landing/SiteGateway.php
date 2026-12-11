<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Landing;

use Bitrix\Landing\PublicAction\Site;
use Bitrix\Main\Loader;

/**
 * The single point CRM V2 reads the sites of landing through: the active sites the current user reads.
 *
 * The sites are read through the public facade of landing, so the rights of landing are those of the current
 * user and are never turned off here: a site the user cannot read in landing does not exist for the caller.
 * No scope of landing is entered and no type is asked for: the request comes from outside landing, and landing
 * then lists every type it serves to the base section. Telling the pages from the stores and the rest is the
 * job of the caller.
 *
 * Landing is an optional dependency: a portal without it has no sites. A refusal of landing is read the same
 * way - there is nothing the user may see.
 *
 * The class is open for the tests alone: the branch without landing is checked on a portal that has it.
 *
 * @internal
 */
class SiteGateway
{
	private const MODULE_ID = 'landing';

	/**
	 * @return list<array{id: int, title: string, type: string, templateCode: string, domain: string}> the active
	 * sites the current user reads in landing; the template code and the domain are empty when the site has none
	 */
	public function listActiveSites(): array
	{
		if (!$this->isLandingAvailable())
		{
			return [];
		}

		$result = Site::getList([
			'select' => ['ID', 'TITLE', 'TYPE', 'TPL_CODE', 'DOMAIN_NAME'],
			'filter' => ['=ACTIVE' => 'Y'],
		]);
		if (!$result->isSuccess())
		{
			return [];
		}

		$sites = [];
		foreach ((array)$result->getResult() as $row)
		{
			$sites[] = [
				'id' => (int)$row['ID'],
				'title' => (string)($row['TITLE'] ?? ''),
				'type' => (string)($row['TYPE'] ?? ''),
				'templateCode' => (string)($row['TPL_CODE'] ?? ''),
				'domain' => (string)($row['DOMAIN_NAME'] ?? ''),
			];
		}

		return $sites;
	}

	protected function isLandingAvailable(): bool
	{
		return Loader::includeModule(self::MODULE_ID);
	}
}
