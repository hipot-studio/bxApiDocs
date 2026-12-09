<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Integration\Sender\Dto;

final readonly class EmailTemplateSelectorSettingsDto
{
	public function __construct(
		public string $entityId,
		public ?string $editUrlTemplate,
		public ?string $createUrl,
	)
	{
	}
}
