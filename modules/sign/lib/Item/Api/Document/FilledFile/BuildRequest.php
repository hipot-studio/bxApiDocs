<?php

namespace Bitrix\Sign\Item\Api\Document\FilledFile;

use Bitrix\Sign\Contract;

class BuildRequest implements Contract\Item
{
	/**
	 * @param string $documentUid uid of the document in the service.
	 * @param string $memberUid client uid of the member, the same one the other member routes take.
	 * @param string|null $unresolvedPlaceholderFiller text the service puts in place of a placeholder it
	 *        could not resolve; null keeps the service behaviour of the signing path.
	 */
	public function __construct(
		public readonly string $documentUid,
		public readonly string $memberUid,
		public readonly ?string $unresolvedPlaceholderFiller = null,
	)
	{}
}
