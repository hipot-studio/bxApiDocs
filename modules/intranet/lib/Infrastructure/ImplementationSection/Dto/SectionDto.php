<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class SectionDto extends Dto
{
	/** @param list<SubsectionDto> $subsections */
	public function __construct(
		public readonly string $code,
		public readonly string $moduleId,
		public readonly string $title,
		public readonly ?int $responsibleId,
		public readonly ?ResponsibleDto $responsible,
		public readonly ProgressDto $progress,
		public readonly array $subsections,
	)
	{
	}
}
