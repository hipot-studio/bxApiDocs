<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Rag\Dto;

final class NoteCollectionDto
{
	public function __construct(
		public readonly string $name,
		public readonly string $description,
	)
	{
	}
}
