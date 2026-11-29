<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface LegacyRecoveryClientInterface extends SavedStateClientInterface
{
	/** Returns the exact host_doc_key and settled_absent=true once DS fences future OPENs. */
	public function retireAbsent(string $docKey, float $deadline): Result;

	/** Requests the optional outcome of an exact closed placement. */
	public function getSavedStateWithClosedOutcome(string $docKey, float $deadline): Result;
}
