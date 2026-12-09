<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

final class TemplateActivity
{
	public function __construct(
		public readonly string $name,
		public readonly string $title,
		public readonly string $type,
	)
	{
	}
}
