<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\AiAgent;

use Bitrix\Bizproc\Public\Command\AiAgent\Dto\SystemAiAgentContext;
use Bitrix\Bizproc\Public\Command\AiAgent\Result\AiAgentOwnershipTransferResult;
use Bitrix\Main\Command\AbstractCommand;

/**
 * Hands the managed instance of the system AI agent of the given system code and context over to another user.
 *
 * Trusted server-side call only: the caller checks application permissions and calls outside its own transaction.
 * The recipient must exist and be active, as for enabling; the employee checks of the grid do not apply here.
 * On an actual owner change, settings become the new configuration fingerprint; the graph must remain intact.
 * An empty expectedConstants array skips only the selected constants check, not identity or copy integrity checks.
 *
 * alreadyOwner performs no writes or notifications and does not validate expectedConstants or copy integrity.
 * After postCommitFailed, getCommitted() is true, but retrying the same transfer does not replay the post-commit
 * actions; the caller must reread the current state.
 */
final class TransferSystemAiAgentOwnershipCommand extends AbstractCommand
{
	/**
	 * @param array<string, mixed> $expectedConstants constants the copy has to carry already, they are never written
	 */
	public function __construct(
		public readonly string $systemCode,
		public readonly SystemAiAgentContext $context,
		public readonly int $newOwnerId,
		public readonly array $expectedConstants = [],
	)
	{
	}

	protected function execute(): AiAgentOwnershipTransferResult
	{
		return (new TransferSystemAiAgentOwnershipCommandHandler())($this);
	}
}
