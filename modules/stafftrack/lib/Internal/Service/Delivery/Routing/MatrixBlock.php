<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * A block of the travel matrix: rows are sources, columns are destinations.
 */
final class MatrixBlock
{
	/**
	 * @param list<list<?int>> $seconds
	 * @param list<list<?int>> $meters
	 * @param list<?float> $sourceSnaps meters from the source to the road
	 * @param list<?float> $destinationSnaps meters from the destination to the road
	 */
	public function __construct(
		public readonly array $seconds,
		public readonly array $meters,
		public readonly array $sourceSnaps,
		public readonly array $destinationSnaps,
	)
	{
	}
}
