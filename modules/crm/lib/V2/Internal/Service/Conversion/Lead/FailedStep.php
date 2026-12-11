<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

/**
 * The step a conversion stopped at after it had written something.
 */
final class FailedStep
{
	/**
	 * @param int $entityTypeId the target that was not created, or the lead when its final update failed
	 */
	public function __construct(
		public readonly int $entityTypeId,
		public readonly string $message,
	)
	{
	}
}
