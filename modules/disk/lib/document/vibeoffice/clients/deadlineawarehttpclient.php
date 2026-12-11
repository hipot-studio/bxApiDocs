<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

interface DeadlineAwareHttpClient
{
	public function getRequestDeadline(): ?float;

	public function setRequestDeadline(?float $deadline): void;

	public function hasRequestDeadlineExpired(): bool;
}
