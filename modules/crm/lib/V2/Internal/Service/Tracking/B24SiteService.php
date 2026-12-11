<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tracking;

use Bitrix\Crm\V2\Internal\Entity\Tracking\B24Site;
use Bitrix\Crm\V2\Internal\Entity\Tracking\ChannelCode;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingAccessDeniedException;
use Bitrix\Crm\V2\Internal\Exception\Tracking\TrackingPointNotFoundException;
use Bitrix\Crm\V2\Internal\Integration\Landing\SiteGateway;
use Bitrix\Crm\V2\Internal\Repository\Tracking\SiteB24Repository;
use Bitrix\Main\SystemException;

/**
 * The sites of Bitrix24 as points of tracking and their exclusion from the call tracker.
 *
 * The sites are the active pages and stores with a domain the current user reads in landing, by the rights of
 * landing; the channel is told by the type and the template, as the screen of legacy tells it. Landing cannot
 * filter its list by a set of types, so the sites are ordered by ID and paged in memory.
 *
 * The exclusion is changed site by site. Unlike the screen, which replaces the whole set of a kind on save, the
 * exclusions of the sites the user does not see are never touched. A site out of the list of the user is "not
 * found" and nothing is written; the right to change it in landing is not needed, the right to change the
 * tracking settings is. The call tracker is rebuilt after every change that succeeds, an unchanged one included,
 * as the screen does.
 *
 * @internal
 */
final class B24SiteService
{
	private const LANDING_TYPE_PAGE = 'PAGE';
	private const LANDING_TYPE_STORE = 'STORE';
	private const TEMPLATE_CRM_SHOP = 'store_v3';

	public function __construct(
		private readonly TrackingAccess $access = new TrackingAccess(),
		private readonly SiteGateway $sites = new SiteGateway(),
		private readonly SiteB24Repository $exclusions = new SiteB24Repository(),
		private readonly TrackingScriptRebuild $rebuild = new TrackingScriptRebuild(),
	)
	{
	}

	/**
	 * @return list<B24Site> the page of the sites, by ID
	 * @throws TrackingAccessDeniedException
	 */
	public function list(int $userId, int $limit, int $offset): array
	{
		$this->access->assertCanRead($userId);

		$excluded = array_flip($this->exclusions->listExcludedIds());
		$sites = [];
		foreach ($this->readSites() as $site)
		{
			$sites[] = self::withExclusion($site, isset($excluded[$site->id]));
		}

		return array_slice($sites, $offset, $limit);
	}

	/**
	 * @return B24Site the site with the exclusion written
	 * @throws TrackingAccessDeniedException
	 * @throws TrackingPointNotFoundException the site is out of the list of the user
	 * @throws SystemException
	 */
	public function setExcluded(int $userId, int $landingSiteId, bool $isExcluded): B24Site
	{
		$this->access->assertCanModify($userId);

		$site = $this->findSite($landingSiteId) ?? throw new TrackingPointNotFoundException($landingSiteId);
		if ($isExcluded)
		{
			$this->exclusions->exclude($site->id, $site->type === B24Site::TYPE_STORE);
		}
		else
		{
			$this->exclusions->include($site->id);
		}

		$this->rebuild->afterSiteChange();

		return self::withExclusion($site, $isExcluded);
	}

	private function findSite(int $landingSiteId): ?B24Site
	{
		foreach ($this->readSites() as $site)
		{
			if ($site->id === $landingSiteId)
			{
				return $site;
			}
		}

		return null;
	}

	/**
	 * @return list<B24Site> the pages and the stores with a domain, by ID, as not excluded
	 */
	private function readSites(): array
	{
		$sites = [];
		foreach ($this->sites->listActiveSites() as $row)
		{
			$site = self::toSite($row);
			if ($site !== null)
			{
				$sites[] = $site;
			}
		}
		usort($sites, static fn(B24Site $a, B24Site $b): int => $a->id <=> $b->id);

		return $sites;
	}

	/**
	 * @param array{id: int, title: string, type: string, templateCode: string, domain: string} $row
	 * @return B24Site|null null - not a page or a store, or without a domain
	 */
	private static function toSite(array $row): ?B24Site
	{
		if ($row['domain'] === '')
		{
			return null;
		}

		[$type, $channelCode] = match ($row['type'])
		{
			self::LANDING_TYPE_PAGE => [B24Site::TYPE_PAGE, ChannelCode::Site24],
			self::LANDING_TYPE_STORE => [
				B24Site::TYPE_STORE,
				$row['templateCode'] === self::TEMPLATE_CRM_SHOP ? ChannelCode::CrmShop : ChannelCode::Shop24,
			],
			default => [null, null],
		};
		if ($type === null)
		{
			return null;
		}

		return new B24Site($row['id'], $row['title'], $row['domain'], $type, $channelCode, false);
	}

	private static function withExclusion(B24Site $site, bool $isExcluded): B24Site
	{
		return new B24Site($site->id, $site->title, $site->domain, $site->type, $site->channelCode, $isExcluded);
	}
}
