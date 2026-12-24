<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Action\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder\BuilderAccessDeniedException;
use Bitrix\BIConnector\Infrastructure\Rest\Support\BuilderRestExceptionFactory;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\SignedBiRead;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\Dataset\WriteDatasetOperations;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\Main\Result;

/**
 * What every builder action does around its operation: the caller as an actor and the answer made of the
 * operation result. The availability of BI Builder to the caller is checked by the entry point before the
 * action (AbstractBuilderController::processBeforeAction()), so an action takes createActor().
 *
 * Used by the builder controllers only, which provide requireResultData(), getCurrentUser() and
 * createAvailabilityCheck().
 */
trait BuilderOperationSupport
{
	/**
	 * The caller once BI Builder is available to them, asked of the same check the entry point asks. Only
	 * for a call the entry point has not checked; an action of a builder controller takes createActor().
	 */
	protected function createAvailableActor(): Actor
	{
		$availability = $this->createAvailabilityCheck()->check((int)$this->getCurrentUser()?->getId());
		if (!$availability->isSuccess())
		{
			throw BuilderRestExceptionFactory::from($availability);
		}

		return $this->createActor();
	}

	/**
	 * The caller of a builder action; BI Builder is already known to be available to them.
	 */
	protected function createActor(): Actor
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId <= 0)
		{
			throw new BuilderAccessDeniedException();
		}

		return new Actor($userId, Channel::Rest, SignedBiRead::isPrivateRestRequest());
	}

	/**
	 * Data of a successful operation. A refusal is rebuilt from the code and the text of its first error
	 * only, plus the allowed access reason, retryAfter, or unavailable table details.
	 *
	 * @param int|null $entityId The record the request addresses; a NotFound lookup may name a related record.
	 */
	protected function answer(Result $result, ?int $entityId = null): array
	{
		if ($result->isSuccess())
		{
			return $result->getData();
		}

		$refusal = (new Result())->addError($result->getErrors()[0]);
		$missingId = $result->getData()['id'] ?? null;
		if (
			$result->getErrors()[0]->getCode() === FailureCode::NotFound->value
			&& is_int($missingId)
			&& $missingId > 0
		)
		{
			$entityId = $missingId;
		}
		$data = $result->getData();
		$reason = $data['reason'] ?? null;
		if ($result->getErrors()[0]->getCode() === FailureCode::Unavailable->value)
		{
			if ($reason === WriteDatasetOperations::TABLE_UNAVAILABLE_REASON)
			{
				$refusal->setData(array_intersect_key($data, ['reason' => true, 'tableName' => true, 'retryAfter' => true]));
			}
			elseif (isset($data['retryAfter']))
			{
				$refusal->setData(['retryAfter' => $data['retryAfter']]);
			}
		}
		if (
			$result->getErrors()[0]->getCode() === FailureCode::AccessDenied->value
			&& BuilderAccessDeniedException::isPublicReason($reason)
		)
		{
			$refusal->setData(['reason' => $reason]);
		}
		// The argument a refusal names goes to `validation[].field`, so the client knows which one to fix.
		$path = $result->getData()['argumentPath'] ?? null;
		if (is_string($path) && $result->getErrors()[0]->getCode() === FailureCode::InvalidArgument->value)
		{
			$refusal->setData(['argumentPath' => $path]);
		}

		return $this->requireResultData(Refusal::withSourceError($refusal, $data['sourceError'] ?? null), $entityId);
	}
}
