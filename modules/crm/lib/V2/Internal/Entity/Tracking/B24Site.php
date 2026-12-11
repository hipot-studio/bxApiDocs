<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Tracking;

/**
 * A site of Bitrix24 - a page or a store of landing with a domain - as a point of tracking, and whether it is
 * excluded from the call tracker.
 *
 * @internal
 */
final readonly class B24Site
{
	public const TYPE_PAGE = 'page';
	public const TYPE_STORE = 'store';

	/**
	 * @param int $id the ID of the site in landing
	 * @param string $type one of the TYPE_* constants
	 */
	public function __construct(
		public int $id,
		public string $title,
		public string $domain,
		public string $type,
		public ChannelCode $channelCode,
		public bool $isExcluded,
	)
	{
	}
}
