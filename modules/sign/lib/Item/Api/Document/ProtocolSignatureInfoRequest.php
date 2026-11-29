<?php

namespace Bitrix\Sign\Item\Api\Document;

use Bitrix\Sign\Contract;

/**
 * Request of API-02: the members of one page of the protocol, named by their uids.
 */
final class ProtocolSignatureInfoRequest implements Contract\Item
{
	public const MEMBER_UIDS_LIMIT = 100;

	/**
	 * @param string[] $memberUids uids of the members the page shows; the endpoint answers about those alone
	 */
	public function __construct(
		public readonly string $documentUid,
		public readonly array $memberUids,
	)
	{
	}
}
