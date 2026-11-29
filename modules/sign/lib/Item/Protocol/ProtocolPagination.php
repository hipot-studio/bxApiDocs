<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Contract;

/**
 * How the members of one document are laid out for a reader: over numbered pages on the screen and over
 * numbered sheets on paper. Both counts come from the members the header itself counts, so a page the
 * reader can reach always holds rows.
 */
final class ProtocolPagination implements Contract\Item
{
	public readonly int $totalPages;
	public readonly int $page;
	public readonly int $offset;

	public function __construct(int $membersTotal, int $pageSize, int $requestedPage)
	{
		$size = max($pageSize, 1);
		// a document nobody is a member of still has a page: its header is printed there
		$this->totalPages = max((int)ceil(max($membersTotal, 0) / $size), 1);
		/**
		 * The page number comes from the address bar, so it is a wish of the reader and not a fact of the
		 * document: a page past the last one would cost the database a scan of the whole table for an empty
		 * answer, and a negative one means nothing at all.
		 */
		$this->page = min(max($requestedPage, 1), $this->totalPages);
		$this->offset = ($this->page - 1) * $size;
	}

	public function hasManyPages(): bool
	{
		return $this->totalPages > 1;
	}

	/**
	 * Whether the walk of the printable view has run into a limit of its own. Two of them guard the walk: the
	 * number of rows read and the number of passes made. The row limit counts the row after the allowed one -
	 * a document of exactly as many members as are allowed is printed, and stopping on that number would read
	 * as a walk cut short and refuse the print on the boundary the interface calls allowed. The pass limit does
	 * not depend on the data: a document stuffed with members the reader may not see returns short chunks of
	 * visible ones and would otherwise be walked whole.
	 */
	public static function walkReachedTheLimit(
		int $rowsRead,
		int $maxRows,
		int $passesRead,
		int $maxPasses,
	): bool
	{
		return $rowsRead > $maxRows || $passesRead >= $maxPasses;
	}

	/**
	 * Whether the printable view refuses the document once the walk is over. A walk cut short is one reason -
	 * the rows it read are not the whole protocol. The other is a walk that ended by itself yet carried more
	 * rows than allowed: the header counts the members at the moment it is read, and a member added during the
	 * walk arrives after that count and past the limit.
	 */
	public static function walkRefusesThePrint(int $rowsRead, int $maxRows, bool $walkedToTheEnd): bool
	{
		return !$walkedToTheEnd || $rowsRead > $maxRows;
	}
}
