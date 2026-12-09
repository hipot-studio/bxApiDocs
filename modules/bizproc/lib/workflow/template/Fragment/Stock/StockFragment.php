<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template\Fragment\Stock;

/**
 * A stock fragment as the module ships it: one package of the catalog with its phrases already put in the
 * language of the reader. It has no row in the library and no author - the code of the package is its
 * identity, and being read from the catalog is what makes it a stock one.
 */
final class StockFragment
{
	/**
	 * @param array $nodes the activities of the top level, as the envelope of a fragment carries them
	 * @param array $links the links between them
	 * @param list<array> $review the declared places to tune by hand, as the package states them
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $name,
		public readonly string $description,
		public readonly int $sort,
		public readonly array $nodes,
		public readonly array $links,
		public readonly array $review,
	)
	{
	}

	/**
	 * The number the library shows: the nodes of the top level, the nested ones are not counted.
	 */
	public function nodeCount(): int
	{
		return count($this->nodes);
	}
}
