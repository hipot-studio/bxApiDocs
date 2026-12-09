<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

/**
 * How much of the workflow tables one reading of the template journal may touch: rows per query and the
 * number of queries to each of the two tables.
 */
final class SamplingLimits
{
	public function __construct(
		public readonly int $rowsPerQuery = 500,
		public readonly int $maxStateQueries = 10,
		public readonly int $maxTrackingQueries = 10,
	)
	{
	}
}
