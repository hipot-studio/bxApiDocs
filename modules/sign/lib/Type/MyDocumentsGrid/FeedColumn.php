<?php

namespace Bitrix\Sign\Type\MyDocumentsGrid;

/**
 * The columns every source of the merged "My documents" feed selects. UNION ALL matches the columns by
 * position, so each source adds them in the order they are declared here.
 */
final class FeedColumn
{
	public const SOURCE = 'FEED_SOURCE';
	public const RELEVANCE = 'STATUS_RELEVANCE';
	public const EVENT_DATE = 'FEED_EVENT_DATE';
	public const OPERATION_ID = 'FEED_OPERATION_ID';
	public const ROW_ID = 'FEED_ROW_ID';

	public const SOURCE_KEDO = 0;
	public const SOURCE_HANDED_OUT = 1;

	/**
	 * A handed-out document never waits for the employee, so it ranks with the KEDO rows that do not.
	 */
	public const HANDED_OUT_RELEVANCE = 1;
}
