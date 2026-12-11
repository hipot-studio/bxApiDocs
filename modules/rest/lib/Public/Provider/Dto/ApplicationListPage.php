<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Provider\Dto;

final readonly class ApplicationListPage
{
	/** @param list<array<string, mixed>> $rows */
	public function __construct(public array $rows, public int $count)
	{
	}
}
