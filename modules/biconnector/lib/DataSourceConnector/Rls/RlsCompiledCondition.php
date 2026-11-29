<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * The condition on the rows of a table as an SQL expression that can be joined to any WHERE with AND.
 */
final readonly class RlsCompiledCondition
{
	public RlsMasker $masker;

	/**
	 * @param string $sql
	 * @param list<string> $fieldCodes Fields of the description the expression reads, for their joins.
	 */
	public function __construct(
		public string $sql,
		public array $fieldCodes,
	)
	{
		$this->masker = new RlsMasker([$sql]);
	}
}
