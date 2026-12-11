<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Tracking;

/**
 * An external site as a point of tracking: the site the call tracker of the end-to-end analytics serves, with the
 * numbers and the emails it replaces on the pages, as the editor crm.tracking.site keeps it.
 *
 * @internal
 */
final readonly class TrackingSite
{
	/**
	 * @param string $host the host of the address, unique among the sites
	 * @param string $address the address without a fragment
	 * @param bool $isInstalled whether the code of the tracker was found on the site
	 * @param list<string> $phones
	 * @param list<string> $emails
	 */
	public function __construct(
		public int $id,
		public string $host,
		public string $address,
		public bool $isActive,
		public bool $isInstalled,
		public array $phones,
		public array $emails,
		public bool $replaceText,
		public bool $enrichText,
		public bool $resolveDuplicates,
	)
	{
	}
}
