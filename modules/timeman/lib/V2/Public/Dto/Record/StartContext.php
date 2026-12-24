<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\Record;

/**
 * The place of a manual start and whether its client can request it and retry. Only the auto start command marks
 * an automatic start.
 */
final readonly class StartContext
{
	public function __construct(
		public ?StartLocation $location = null,
		public bool $supportsStartLocationRetry = false,
	)
	{
	}
}
