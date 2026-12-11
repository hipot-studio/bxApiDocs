<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Tracking;

/**
 * The numbers and the emails of the pool a stored source holds: the call tracker replaces them on the sites for
 * the visitors of the source, and the calls and the mail to them are counted to it.
 *
 * @internal
 */
final readonly class SourceDistribution
{
	/**
	 * @param int $sourceId the ID of the stored record of the source
	 * @param list<string> $phones in the order stored
	 * @param list<string> $emails in the order stored
	 */
	public function __construct(
		public int $sourceId,
		public array $phones,
		public array $emails,
	)
	{
	}
}
