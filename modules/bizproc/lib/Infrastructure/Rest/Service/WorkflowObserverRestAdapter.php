<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Service;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Infrastructure\Rest\Exception\ObserverRestException;
use Bitrix\Bizproc\Infrastructure\Rest\Exception\ObserverStorageFailureException;
use Bitrix\Bizproc\Infrastructure\Rest\Response\ObserverChangeResponse;
use Bitrix\Bizproc\Infrastructure\Rest\Response\ObserverListResponse;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\AddWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\DeleteWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\SetWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\WorkflowObserversResult;
use Bitrix\Bizproc\Public\Provider\WorkflowObserverProvider;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Internal\InternalException;

/**
 * Runs the REST methods of the observers of a process on the API of the observers and turns its result into
 * the responses and the exceptions of REST V3.
 */
final class WorkflowObserverRestAdapter
{
	private const ACCESS_SERVICE_ID = 'bizproc.workflow.observer.access';

	public function list(string $workflowId, int $userId): ObserverListResponse
	{
		$isAdmin = (new \CBPWorkflowTemplateUser($userId))->isAdmin();
		if (!$isAdmin && !$this->canViewTimeline($workflowId, $userId))
		{
			throw new AccessDeniedException();
		}

		// The provider answers an empty list for a missing process, so the existence is checked apart.
		if (!$this->workflowExists($workflowId))
		{
			throw $isAdmin ? ObserverRestException::workflowNotFound() : new AccessDeniedException();
		}

		return new ObserverListResponse((new WorkflowObserverProvider())->getUserIds($workflowId));
	}

	/**
	 * @param list<int> $userIds
	 */
	public function add(string $workflowId, array $userIds, int $userId): ObserverChangeResponse
	{
		$command = new AddWorkflowObserversCommand($workflowId, $this->toCodes($userIds), $userId, false);

		return $this->toChangeResponse($command->run());
	}

	/**
	 * @param list<int> $userIds
	 */
	public function delete(string $workflowId, array $userIds, int $userId): ObserverChangeResponse
	{
		$command = new DeleteWorkflowObserversCommand($workflowId, $this->toCodes($userIds), $userId, false);

		return $this->toChangeResponse($command->run());
	}

	/**
	 * @param list<int> $userIds
	 */
	public function set(string $workflowId, array $userIds, int $userId): ObserverChangeResponse
	{
		$command = new SetWorkflowObserversCommand($workflowId, $this->toCodes($userIds), $userId, false);

		return $this->toChangeResponse($command->run());
	}

	private function canViewTimeline(string $workflowId, int $userId): bool
	{
		/** @var WorkflowAccessService $accessService */
		$accessService = ServiceLocator::getInstance()->get(self::ACCESS_SERVICE_ID);

		return $accessService->canViewTimeline(new CanViewTimelineRequest($workflowId, $userId))->isSuccess();
	}

	private function workflowExists(string $workflowId): bool
	{
		$row = WorkflowStateTable::query()
			->setSelect(['ID'])
			->where('ID', $workflowId)
			->setLimit(1)
			->fetch()
		;

		return $row !== false;
	}

	/**
	 * @param list<int> $userIds
	 * @return list<string>
	 */
	private function toCodes(array $userIds): array
	{
		return array_map(static fn(int $id): string => 'user_' . $id, array_values($userIds));
	}

	private function toChangeResponse(WorkflowObserversResult $result): ObserverChangeResponse
	{
		if ($result->isSuccess())
		{
			return new ObserverChangeResponse($result->addedUserIds, $result->removedUserIds);
		}

		$error = $result->getErrors()[0] ?? null;
		$code = $error?->getCode();
		if ($code === null || $code === '' || $code === 0)
		{
			throw new InternalException(new \RuntimeException((string)$error?->getMessage()));
		}

		throw match ((string)$code)
		{
			WorkflowObserversResult::ERROR_ACCESS_DENIED => new AccessDeniedException(),
			WorkflowObserversResult::ERROR_FEATURE_DISABLED => ObserverRestException::featureDisabled(),
			WorkflowObserversResult::ERROR_STORAGE_FAILURE => new ObserverStorageFailureException(
				$result->addedUserIds,
				$result->removedUserIds,
				$result->uncertainUserIds,
			),
			default => ObserverRestException::fromApiError((string)$code, $error->getMessage()),
		};
	}
}
