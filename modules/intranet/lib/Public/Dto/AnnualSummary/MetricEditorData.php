<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Dto\AnnualSummary;

final class MetricEditorData
{
	public function __construct(
		public readonly array $user,
		public readonly array $fields,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'user' => $this->user,
			'fields' => $this->fields,
		];
	}
}
