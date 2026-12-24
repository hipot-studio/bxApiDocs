<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * The condition on the rows of a table as an SQL expression that can be joined to any WHERE with AND.
 */
final readonly class RlsCompiledCondition
{
	public RlsMasker $masker;

	/**
	 * @var list<string> Fragments the masker hides: the expression, the conditions of the parents and the
	 * conditions of the branches.
	 */
	public array $maskFragments;

	/**
	 * @param string $sql
	 * @param list<string> $fieldCodes Fields of the description the expression reads, for their joins.
	 * @param list<string> $maskFragments Fragments of the conditions of the parents inside the expression.
	 * @param array<int, RlsCompiledCondition> $unionBranches The same condition compiled for each branch of the UNION
	 * of the table, by the index of the branch.
	 */
	public function __construct(
		public string $sql,
		public array $fieldCodes,
		array $maskFragments = [],
		public array $unionBranches = [],
	)
	{
		$fragments = [$sql, ...$maskFragments];
		foreach ($unionBranches as $branch)
		{
			array_push($fragments, ...$branch->maskFragments);
		}

		$this->maskFragments = $fragments;
		$this->masker = new RlsMasker($fragments);
	}
}
