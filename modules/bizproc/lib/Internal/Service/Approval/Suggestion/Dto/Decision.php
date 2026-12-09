<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto;

use Bitrix\Main\Type\DateTime;

/**
 * One manual answer of an employee on an approval task: the task, the document of its process,
 * whether it was "yes" and when it was given.
 */
final readonly class Decision
{
	/**
	 * @param array{0: string, 1: string, 2: string} $documentId
	 */
	public function __construct(
		public int $taskId,
		public array $documentId,
		public bool $approve,
		public DateTime $decidedAt,
	)
	{
	}
}
