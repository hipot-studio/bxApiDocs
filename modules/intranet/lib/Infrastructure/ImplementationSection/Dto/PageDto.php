<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class PageDto extends Dto
{
	/** @param list<SectionDto> $sections */
	public function __construct(
		public readonly HeaderDto $header,
		public readonly array $sections,
		public readonly ProgressDto $overallProgress,
	)
	{
	}
}
