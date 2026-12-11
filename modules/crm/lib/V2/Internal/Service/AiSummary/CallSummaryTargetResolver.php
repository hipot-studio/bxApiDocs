<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\AiSummary;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Internal\Integration\Voximplant\CallClientResolver;
use Bitrix\Crm\V2\Internal\Service\Summary\SummaryConcealment;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class CallSummaryTargetResolver
{
	public function __construct(
		private readonly CallClientResolver $callResolver = new CallClientResolver(),
		private readonly ClientSummaryVisibility $visibility = new ClientSummaryVisibility(),
		private readonly LeadSummaryTargetResolver $leadResolver = new LeadSummaryTargetResolver(),
		private readonly ?CallSummaryAvailability $availability = null,
	)
	{
	}

	/** @return Result Success carries target ItemIdentifier and nullable sourceLeadId. */
	public function resolve(string $callId, int $userId): Result
	{
		if (trim($callId) === '')
		{
			return $this->refuse('invalid_request', 'The call is not named.');
		}
		if (!($this->availability ?? new CallSummaryAvailability($this->visibility))->isAvailableFor($userId))
		{
			return $this->refuse('summary_unavailable', 'The client summary is not available.');
		}
		$call = $this->callResolver->resolve($callId);
		if ($call === null || !$call->hasParticipant($userId))
		{
			return $this->refuse('call_not_found', 'The call is unknown.');
		}
		$sourceLeadId = $call->getSourceLeadId();
		$target = $call->getClient();
		if ($sourceLeadId !== null)
		{
			$resolved = $this->leadResolver->resolve($sourceLeadId, $userId);
			if (!$resolved->isSuccess())
			{
				return $this->refuse('access_denied', 'Access denied.');
			}
			$target = $resolved->getData()['target']->item;
		}
		elseif ($target === null)
		{
			return $this->refuse('no_client', 'The call has no client to write a summary of.');
		}
		elseif (!$this->visibility->isElementReadable($userId, $target->getEntityTypeId(), $target->getEntityId()))
		{
			return $this->refuse('access_denied', 'Access denied.');
		}

		$holder = $call->getClientHolder();
		if ($holder !== null && (new SummaryConcealment($userId))->isClientClosed(
			$holder->getEntityTypeId(), $holder->getCategoryId(), $target->getEntityTypeId(),
		))
		{
			return $this->refuse('access_denied', 'Access denied.');
		}

		return (new Result())->setData(['target' => $target, 'sourceLeadId' => $sourceLeadId]);
	}

	public function isLaunchAllowed(
		string $callId,
		int $userId,
		?int $sourceLeadId,
		ItemIdentifier $target,
	): bool
	{
		$result = $this->resolve($callId, $userId);
		if (!$result->isSuccess())
		{
			return false;
		}
		$data = $result->getData();
		$actual = $data['target'];

		return $data['sourceLeadId'] === $sourceLeadId
			&& $actual->getEntityTypeId() === $target->getEntityTypeId()
			&& $actual->getEntityId() === $target->getEntityId();
	}

	private function refuse(string $code, string $message): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
