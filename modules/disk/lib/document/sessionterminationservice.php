<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document;

interface SessionTerminationService
{
	public function terminateSessionsWithInsufficientRights(): void;

	/**
	 * Ends every session of the object whatever the rights are: the object has gone to the trash can, where nothing
	 * reaches it. Used by the trash terminator.
	 */
	public function terminateAllSessions(): void;
}