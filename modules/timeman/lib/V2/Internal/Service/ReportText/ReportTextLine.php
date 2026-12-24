<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\ReportText;

/**
 * A line of a work report text as a plain text field shows it.
 */
final class ReportTextLine
{
	/**
	 * @param string $plain the visible text of the line, empty for a blank or an invisible line
	 * @param int $start byte offset of the line markup in the source text, the bounds of the line excluded
	 * @param int $end byte offset right after the line markup in the source text
	 * @param array<int, string> $containers tags open before the slice, keyed by opening token index, outermost first
	 * @param array<int, string> $endContainers tags open after the slice, keyed by opening token index, outermost first
	 * @param bool $isItemHead the line opens an item of a list
	 * @param int|null $atomicBlock lines of one table or code block share it
	 */
	public function __construct(
		public readonly ReportTextLineKind $kind,
		public readonly string $plain,
		public readonly int $start,
		public readonly int $end,
		public readonly array $containers,
		public readonly array $endContainers,
		public readonly bool $isItemHead,
		public readonly ?int $atomicBlock,
	)
	{
	}
}
