<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\AiAgent\Result;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Public\Command\AiAgent\Enum\SystemAiAgentErrorCode;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Reports the invocation's commit fact without publishing internal transfer data.
 * Notification delivery and completion of a previous invocation cannot be inferred from this result.
 */
final class AiAgentOwnershipTransferResult extends Result
{
	private function __construct(private readonly ?bool $committed)
	{
		parent::__construct();
	}

	public static function fromServiceResult(Result $result, ?bool $committed): self
	{
		if ($committed === true && $result->isSuccess())
		{
			return self::createSuccess();
		}

		$code = $result->getError()?->getCode();

		return self::createFailure(is_string($code) ? $code : 'transferFailed', $committed);
	}

	/**
	 * Builds a confirmed commit with no observed failure.
	 *
	 * @return self
	 */
	public static function createSuccess(): self
	{
		return new self(true);
	}

	/**
	 * Builds a safe public rejection, preserving the invocation's commit fact.
	 *
	 * @param string $code reason to sanitize against the public allowlist
	 * @param bool|null $committed false for no write or confirmed pre-commit rollback, null when unknown
	 * @return self
	 */
	public static function createFailure(string $code = 'transferFailed', ?bool $committed = false): self
	{
		$code = match ($committed)
		{
			true => 'postCommitFailed',
			null => 'commitUnknown',
			false => match ($code)
			{
				'invalidArgument', 'accessDenied', 'templateStale', 'invalidRecipient', 'alreadyOwner',
				'transferFailed', 'AI_AGENTS_UNAVAILABLE_BY_REGION', 'AI_AGENTS_UNAVAILABLE_BY_TARIFF',
				SystemAiAgentErrorCode::AgentNotAvailable->value,
				SystemAiAgentErrorCode::ConfigurationConflict->value,
				SystemAiAgentErrorCode::OperationConflict->value => $code,
				SystemAiAgentErrorCode::InvalidUser->value => 'invalidRecipient',
				SystemAiAgentErrorCode::InvalidContext->value,
				SystemAiAgentErrorCode::UnknownParameter->value,
				SystemAiAgentErrorCode::MissingRequiredParameter->value,
				SystemAiAgentErrorCode::InvalidParameter->value,
				SystemAiAgentErrorCode::UnknownConstant->value,
				SystemAiAgentErrorCode::MissingRequiredConstant->value,
				SystemAiAgentErrorCode::InvalidConstant->value => 'invalidArgument',
				default => 'transferFailed',
			},
		};
		$message = match ($code)
		{
			'invalidArgument' => ErrorMessage::AI_AGENT_TRANSFER_INVALID_ARGUMENT->get(),
			'commitUnknown' => ErrorMessage::AI_AGENT_TRANSFER_COMMIT_UNKNOWN->get(),
			'postCommitFailed' => ErrorMessage::AI_AGENT_TRANSFER_POST_COMMIT_FAILED->get(),
			'accessDenied' => ErrorMessage::ACCESS_DENIED->get(),
			'invalidRecipient' => ErrorMessage::AI_AGENT_TRANSFER_INVALID_RECIPIENT->get(),
			'alreadyOwner' => ErrorMessage::AI_AGENT_TRANSFER_ALREADY_OWNER->get(),
			SystemAiAgentErrorCode::AgentNotAvailable->value,
			SystemAiAgentErrorCode::ConfigurationConflict->value,
			SystemAiAgentErrorCode::OperationConflict->value => SystemAiAgentErrorCode::from($code)->getMessage(),
			default => ErrorMessage::UNKNOWN_ERROR->get(),
		};
		$result = new self($committed);
		$result->addError(
			$code === 'AI_AGENTS_UNAVAILABLE_BY_TARIFF'
				? (new AiAgentsFeature())->makeUnavailableByTariffError()
				: new Error($message, $code),
		);

		return $result;
	}

	/**
	 * Returns true for a confirmed commit, false for confirmed no write, or null when unknown.
	 *
	 * @return bool|null
	 */
	public function getCommitted(): ?bool
	{
		return $this->committed;
	}
}
