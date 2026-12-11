<?php

namespace Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

final class Transcribe extends Base
{
	public function code(): string
	{
		return 'TRANSCRIBE';
	}

	public function sortOrder(): ?int
	{
		return 100;
	}
}
