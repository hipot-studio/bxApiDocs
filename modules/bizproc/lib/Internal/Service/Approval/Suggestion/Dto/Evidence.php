<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto;

use Bitrix\Main\Type\DateTime;

/**
 * One manual decision of the employee next to the document it was taken on, as the document reads now
 * ({@see \CBPDocumentService::getDocument()}).
 *
 * The time is the moment of the manual answer: by it the suggestions tell the fields that grow or fall
 * with time.
 */
final class Evidence
{
	public function __construct(
		public readonly int $taskId,
		public readonly bool $approve,
		public readonly array $document,
		public readonly ?DateTime $decidedAt = null,
	)
	{
	}
}
