<?php

namespace Bitrix\UI\DataGrid;

/**
 * The id of a row as a request brings it: a string, which a data source gets as the id its rows have.
 */
final class RowId
{
	/**
	 * A string of a number becomes the number, as the ids of the rows come; one that does not
	 * read back the same, such as "007" or a number past the integers, stays a string.
	 */
	public static function normalize(int|string $id): int|string
	{
		if (is_string($id) && preg_match('/^-?\d+$/', $id) && (string)(int)$id === $id)
		{
			return (int)$id;
		}

		return $id;
	}
}
