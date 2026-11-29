<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface SavedStateClientInterface
{
	/** Whether platform responses arrive over HTTPS with certificate verification enabled. */
	public function isTrustedTransport(): bool;

	/**
	 * Returns validated ready, editor_key, rev and optional reopen_from_host.
	 * Either positive outcome names its placement. Only ready confirms a clean close.
	 * A supplied monotonic deadline bounds the complete request.
	 */
	public function getSavedState(string $docKey, ?float $deadline = null): Result;
}
