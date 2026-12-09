<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\NodeFilterCheck\Dto;

final class CheckRequest
{
	/**
	 * @param array $templateFields `TEMPLATE`, `PARAMETERS`, `VARIABLES`, `CONSTANTS` of the scheme open in the editor
	 * @param array $filterSettings One `FilterSettings` record: `id`, `targetEntityTypeId`, `sourceMode`,
	 *     `conditions{items}`, optional `targetEntityKey` and `sourceFilterId`
	 */
	public function __construct(
		public readonly int $templateId,
		public readonly array $templateFields,
		public readonly array $templateDocumentType,
		public readonly string $nodeName,
		public readonly array $filterSettings,
	)
	{
	}
}
