<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Response\WorkflowTemplateHistoryService;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeEntry;
use Bitrix\Bizproc\Result;

final class GetVersionDifferencesResponse extends Result
{
	/**
	 * @return TemplateChangeEntry[]
	 */
	public function getDifferences(): array
	{
		return $this->data['differences'] ?? [];
	}

	/**
	 * @param TemplateChangeEntry[] $differences
	 */
	public function setDifferences(array $differences): static
	{
		$this->data['differences'] = $differences;

		return $this;
	}
}
