<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission;

use Bitrix\Rest\Internal\Exception\Admission\RestAccessDenialExceptionInterface;

interface GrantingStrategyInterface
{
	/**
	 * An empty list means the denial stays in force.
	 *
	 * @return list<LiftedDenialDto>
	 */
	public function lift(RestAccessDenialExceptionInterface $denial, AdmissionCheck $deniedBy): array;
}
