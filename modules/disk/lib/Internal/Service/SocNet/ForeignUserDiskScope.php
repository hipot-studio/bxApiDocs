<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SocNet;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;

/**
 * Whether a page of the personal disk of a user is opened by another authorized user on a portal page
 * (the template bitrix24 or air) of a site that is not an extranet.
 *
 * It neither reads the rights of Disk nor asks socialnetwork.
 */
final class ForeignUserDiskScope
{
	private const PORTAL_TEMPLATE_IDS = ['bitrix24', 'air'];

	/** @var \Closure(string): mixed */
	private readonly \Closure $constantReader;

	/** @var \Closure(string): bool */
	private readonly \Closure $extranetSiteChecker;

	/** @var \Closure(): int */
	private readonly \Closure $currentUserIdProvider;

	/**
	 * @param \Closure(string): mixed|null $constantReader Value of a named constant, null when it is not defined.
	 * The page constants are defined once per process, so tests put their own reader here.
	 * @param \Closure(string): bool|null $extranetSiteChecker Whether the site is an extranet one.
	 * @param \Closure(): int|null $currentUserIdProvider The current user, 0 when nobody is authorized.
	 */
	public function __construct(
		?\Closure $constantReader = null,
		?\Closure $extranetSiteChecker = null,
		?\Closure $currentUserIdProvider = null,
	)
	{
		$this->constantReader = $constantReader
			?? static fn (string $name): mixed => defined($name) ? constant($name) : null;
		$this->extranetSiteChecker = $extranetSiteChecker
			?? static fn (string $siteId): bool => Loader::includeModule('extranet')
				&& \CExtranet::IsExtranetSite($siteId)
		;
		$this->currentUserIdProvider = $currentUserIdProvider
			?? static fn (): int => (int)CurrentUser::get()->getId();
	}

	public function appliesTo(int $routeUserId): bool
	{
		if ($routeUserId <= 0)
		{
			return false;
		}

		$currentUserId = ($this->currentUserIdProvider)();
		if ($currentUserId <= 0 || $currentUserId === $routeUserId)
		{
			return false;
		}

		if (!in_array(($this->constantReader)('SITE_TEMPLATE_ID'), self::PORTAL_TEMPLATE_IDS, true))
		{
			return false;
		}

		$siteId = ($this->constantReader)('SITE_ID');
		if (!is_string($siteId) || $siteId === '')
		{
			return false;
		}

		return !($this->extranetSiteChecker)($siteId);
	}
}
