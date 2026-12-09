<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24;

use Bitrix\Main\Loader;

class PortalMemberId
{
	public function get(): ?string
	{
		if (!$this->isBitrix24Available())
		{
			return null;
		}

		$memberId = $this->readMemberId();

		return $memberId !== '' ? $memberId : null;
	}

	protected function isBitrix24Available(): bool
	{
		return Loader::includeModule('bitrix24') && class_exists(\CBitrix24::class);
	}

	protected function readMemberId(): string
	{
		return (string)\CBitrix24::getMemberId();
	}
}
