<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Controller\Workflow;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Controller\Base;
use Bitrix\Bizproc\Internal\Config\WorkflowObserversFeature;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\AddWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\DeleteWorkflowObserversCommand;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\WorkflowObserversResult;
use Bitrix\Bizproc\UI\WorkflowObserversView;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

/**
 * The observers of a process in its card: add, delete and reread them as the current user.
 */
class Observer extends Base
{
	public const ERROR_CODE_INVALID_INPUT = 'BIZPROC_WORKFLOW_OBSERVER_INVALID_INPUT';
	public const ERROR_CODE_INTERNAL = 'BIZPROC_WORKFLOW_OBSERVER_INTERNAL_ERROR';

	private const LOGGER_ID = 'bizproc.workflow_observer';

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();
		$postOnly = [
			'+prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			],
		];
		$configureActions['add'] = $postOnly;
		$configureActions['delete'] = $postOnly;

		return $configureActions;
	}

	/**
	 * @param array $userIds ids of the users to make observers
	 * @return array{items: list<array{id: int, name: string, avatar: ?string, profileUrl: string}>, canEdit: bool}|null
	 */
	public function addAction(string $workflowId, array $userIds): ?array
	{
		if (!$this->checkFeature() || !$this->checkWorkflowId($workflowId))
		{
			return null;
		}

		$userIds = $this->normalizeUserIds($userIds);
		if ($userIds === null)
		{
			$this->addInvalidInputError();

			return null;
		}

		$currentUserId = $this->getCurrentUserId();

		return $this->runSafely(
			'add',
			$workflowId,
			fn(): ?array => $this->change(
				new AddWorkflowObserversCommand($workflowId, self::toCodes($userIds), $currentUserId, false),
				$workflowId,
				$currentUserId,
			),
		);
	}

	/**
	 * @return array{items: list<array{id: int, name: string, avatar: ?string, profileUrl: string}>, canEdit: bool}|null
	 */
	public function deleteAction(string $workflowId, int $observerId): ?array
	{
		if (!$this->checkFeature() || !$this->checkWorkflowId($workflowId))
		{
			return null;
		}

		if ($observerId <= 0)
		{
			$this->addInvalidInputError();

			return null;
		}

		$currentUserId = $this->getCurrentUserId();

		return $this->runSafely(
			'delete',
			$workflowId,
			fn(): ?array => $this->change(
				new DeleteWorkflowObserversCommand($workflowId, self::toCodes([$observerId]), $currentUserId, false),
				$workflowId,
				$currentUserId,
			),
		);
	}

	/**
	 * @param int $viewedUserId the user the card is opened for; the current one when not given
	 * @return array{items: list<array{id: int, name: string, avatar: ?string, profileUrl: string}>, canEdit: bool}|null
	 */
	public function listAction(string $workflowId, int $viewedUserId = 0): ?array
	{
		if (!$this->checkFeature() || !$this->checkWorkflowId($workflowId))
		{
			return null;
		}

		$currentUserId = $this->getCurrentUserId();
		if ($viewedUserId <= 0)
		{
			$viewedUserId = $currentUserId;
		}

		return $this->runSafely(
			'list',
			$workflowId,
			function () use ($workflowId, $viewedUserId, $currentUserId): ?array {
				if (!$this->canViewCard($workflowId, $viewedUserId, $currentUserId))
				{
					$this->addError(new Error(
						WorkflowAccessService::getViewAccessDeniedError()->getMessage(),
						WorkflowObserversResult::ERROR_ACCESS_DENIED,
					));

					return null;
				}

				return (new WorkflowObserversView($workflowId, $currentUserId))->jsonSerialize();
			},
		);
	}

	private function change(
		AddWorkflowObserversCommand|DeleteWorkflowObserversCommand $command,
		string $workflowId,
		int $currentUserId,
	): ?array
	{
		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return (new WorkflowObserversView($workflowId, $currentUserId))->jsonSerialize();
	}

	/**
	 * The same rule as the slider of the card applies (bizproc.workflow.info, prepareSliderResult()).
	 */
	private function canViewCard(string $workflowId, int $viewedUserId, int $currentUserId): bool
	{
		if ((new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser))->isAdmin())
		{
			return true;
		}

		$response = (new WorkflowAccessService())->canViewTimeline(
			new CanViewTimelineRequest(workflowId: $workflowId, userId: $viewedUserId)
		);
		if (!$response->isSuccess())
		{
			return false;
		}

		return $currentUserId === $viewedUserId || \CBPHelper::checkUserSubordination($currentUserId, $viewedUserId);
	}

	/**
	 * The base controller would answer with the text of the exception in debug mode, hence the own catch.
	 * Errors are caught as well: a TypeError of the storage must not leak its details either.
	 */
	private function runSafely(string $action, string $workflowId, callable $run): ?array
	{
		try
		{
			return $run();
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID)?->error(
				'The action {action} of the observers of the process {workflowId} failed',
				[
					'action' => $action,
					'workflowId' => $workflowId,
					'exception' => $exception,
				]
			);

			$this->addError(new Error(
				(string)Loc::getMessage('BIZPROC_CONTROLLER_WORKFLOW_OBSERVER_INTERNAL_ERROR'),
				self::ERROR_CODE_INTERNAL,
			));

			return null;
		}
	}

	private function checkFeature(): bool
	{
		if (WorkflowObserversFeature::isEnabled())
		{
			return true;
		}

		$this->addError(new Error(
			(string)Loc::getMessage('BIZPROC_CONTROLLER_WORKFLOW_OBSERVER_FEATURE_DISABLED'),
			WorkflowObserversResult::ERROR_FEATURE_DISABLED,
		));

		return false;
	}

	private function checkWorkflowId(string $workflowId): bool
	{
		if (trim($workflowId) !== '')
		{
			return true;
		}

		$this->addError(new Error(
			(string)Loc::getMessage('BIZPROC_CONTROLLER_WORKFLOW_OBSERVER_WORKFLOW_ID_EMPTY'),
			WorkflowObserversResult::ERROR_WORKFLOW_ID_EMPTY,
		));

		return false;
	}

	private function addInvalidInputError(): void
	{
		$this->addError(new Error(
			(string)Loc::getMessage('BIZPROC_CONTROLLER_WORKFLOW_OBSERVER_INVALID_INPUT'),
			self::ERROR_CODE_INVALID_INPUT,
		));
	}

	/**
	 * @return list<int>|null unique positive ids, or null when any value is not one
	 */
	private function normalizeUserIds(array $userIds): ?array
	{
		if (!$userIds)
		{
			return null;
		}

		$normalized = [];
		foreach ($userIds as $userId)
		{
			if (is_string($userId) && preg_match('/^\d+$/', $userId))
			{
				$userId = (int)$userId;
			}

			if (!is_int($userId) || $userId <= 0)
			{
				return null;
			}

			$normalized[$userId] = $userId;
		}

		return array_values($normalized);
	}

	/**
	 * @param list<int> $userIds
	 * @return list<string>
	 */
	private static function toCodes(array $userIds): array
	{
		return array_map(static fn(int $userId): string => 'user_' . $userId, $userIds);
	}

	private function getCurrentUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
