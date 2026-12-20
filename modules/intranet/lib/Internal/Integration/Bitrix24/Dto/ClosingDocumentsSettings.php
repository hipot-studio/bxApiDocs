<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Bitrix24\Dto;

class ClosingDocumentsSettings
{
	/** @var string[] */
	public readonly array $accessCodes;

	public function __construct(
		public readonly bool $allEmployees,
		string ...$accessCodes,
	)
	{
		$this->accessCodes = $accessCodes;
	}
}
