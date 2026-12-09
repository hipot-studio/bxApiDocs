<?php

namespace Bitrix\UI\DataGrid;

/**
 * The total of a column the header of a group shows under it.
 */
enum Aggregate: string
{
	/** The sum of the numbers or of the sums of the rows of the group, shown at all times. */
	case Sum = 'sum';
	/**
	 * The people of a column of users, their photos in the header of a collapsed group ({@see GroupTotal::people()}).
	 */
	case People = 'people';
	/**
	 * The rows of the group by the values of a list column, a bar in the header of a collapsed group
	 * ({@see GroupTotal::distribution()}).
	 */
	case Distribution = 'distribution';
}
