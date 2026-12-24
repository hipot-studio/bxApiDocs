<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * The keys of the rows of a parent table that pass its condition, read beforehand, for a child table on another
 * connection.
 */
final readonly class RlsParentKeyList
{
	/**
	 * @param list<string> $keys Integer keys; an empty list when no parent row passes.
	 */
	public function __construct(
		public array $keys,
	)
	{
	}
}
