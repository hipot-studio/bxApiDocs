<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto;

/**
 * One manual decision of the employee next to the document it was taken on, as the document reads now
 * ({@see \CBPDocumentService::getDocument()}).
 */
final class Evidence
{
	public function __construct(
		public readonly int $taskId,
		public readonly bool $approve,
		public readonly array $document,
	)
	{
	}
}
