<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * The keys of the rows of a parent table that pass its condition, as a subquery that runs on its own.
 */
final readonly class RlsParentKeyQuery
{
	public RlsMasker $masker;

	/**
	 * @param string $sql Subquery with the single column K; it references no alias of an outer query.
	 * @param list<string> $maskFragments SQL fragments of the condition of the parent.
	 */
	public function __construct(
		public string $sql,
		public array $maskFragments,
	)
	{
		$this->masker = new RlsMasker($maskFragments);
	}
}
