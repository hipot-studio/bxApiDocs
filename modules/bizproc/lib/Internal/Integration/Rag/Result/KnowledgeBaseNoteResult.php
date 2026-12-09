<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Rag\Result;

use Bitrix\Bizproc\Result;

final class KnowledgeBaseNoteResult extends Result
{
	public function __construct(
		public readonly string $uid,
	)
	{
		parent::__construct();
	}
}
