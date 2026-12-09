<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\AiAgent;

use Bitrix\Bizproc\Public\Command\AiAgent\Result\AiAgentOwnershipTransferResult;
use Bitrix\Main\Command\AbstractCommand;

/**
 * Transfers one launched AI-agent copy on behalf of the explicitly supplied actor.
 *
 * The server caller authenticates the actor; the transfer checks that actor's rights on the copy.
 * Call only after committing the caller's external transaction. The transfer owns its transaction,
 * and neither a shared transaction with the caller nor completion of notification delivery is promised.
 */
final class TransferAiAgentOwnershipCommand extends AbstractCommand
{
	/**
	 * Keeps raw identifiers until validation, before any conversion or domain operation.
	 *
	 * @param mixed $templateId identifier of the launched AI-agent copy
	 * @param mixed $expectedOwnerId owner observed by the caller
	 * @param mixed $newOwnerId employee receiving the copy
	 * @param mixed $actorId authenticated actor, required even when a global current user exists
	 */
	public function __construct(
		public readonly mixed $templateId,
		public readonly mixed $expectedOwnerId,
		public readonly mixed $newOwnerId,
		public readonly mixed $actorId = null,
	)
	{
	}

	protected function execute(): AiAgentOwnershipTransferResult
	{
		return (new TransferAiAgentOwnershipCommandHandler())($this);
	}
}
