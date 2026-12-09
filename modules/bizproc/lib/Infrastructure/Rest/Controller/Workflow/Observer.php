<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Controller\Workflow;

use Bitrix\Bizproc\Infrastructure\Rest\Controller\AbstractRestController;
use Bitrix\Bizproc\Infrastructure\Rest\Dto\WorkflowObserverDto;
use Bitrix\Bizproc\Infrastructure\Rest\Exception\ObserverRestException;
use Bitrix\Bizproc\Infrastructure\Rest\Exception\ObserverStorageFailureException;
use Bitrix\Bizproc\Infrastructure\Rest\Request\ObserverChangeRequest;
use Bitrix\Bizproc\Infrastructure\Rest\Request\ObserverListRequest;
use Bitrix\Bizproc\Infrastructure\Rest\Response\ObserverChangeResponse;
use Bitrix\Bizproc\Infrastructure\Rest\Response\ObserverListResponse;
use Bitrix\Bizproc\Infrastructure\Rest\Service\ObserverInputValidator;
use Bitrix\Bizproc\Infrastructure\Rest\Service\WorkflowObserverRestAdapter;
use Bitrix\Bizproc\Internal\Config\WorkflowObserversFeature;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Exception\AccessDeniedException;

/**
 * REST V3 methods of the observers of a business process: bizproc.workflow.observer.list|add|delete|set.
 *
 * The values are taken from the decoded JSON body, not from the request objects: the request objects only
 * give the framework the types and the required fields (and the MCP schema).
 */
#[DtoType(WorkflowObserverDto::class)]
final class Observer extends AbstractRestController
{
	/**
	 * @restMethod bizproc.workflow.observer.list
	 * @throws AccessDeniedException
	 * @throws ObserverRestException
	 */
	#[McpTool(
		toolSetCode: 'bizproc_rest',
		descriptionOverride: 'List the user IDs of all observers of a business process (workflow) by workflowId,'
			. ' without pagination.',
	)]
	public function listAction(ObserverListRequest $request): ObserverListResponse
	{
		$workflowId = (new ObserverInputValidator())->workflowId($this->getJson());

		return (new WorkflowObserverRestAdapter())->list($workflowId, $this->getCurrentUserId());
	}

	/**
	 * @restMethod bizproc.workflow.observer.add
	 * @throws AccessDeniedException
	 * @throws ObserverRestException
	 * @throws ObserverStorageFailureException
	 */
	#[McpTool(
		toolSetCode: 'bizproc_rest',
		descriptionOverride: 'Add users (userIds) as observers of a business process (workflow);'
			. ' current observers are kept, not re-added.',
	)]
	public function addAction(ObserverChangeRequest $request): ObserverChangeResponse
	{
		[$workflowId, $userIds] = $this->readChangeInput();

		return (new WorkflowObserverRestAdapter())->add($workflowId, $userIds, $this->getCurrentUserId());
	}

	/**
	 * @restMethod bizproc.workflow.observer.delete
	 * @throws AccessDeniedException
	 * @throws ObserverRestException
	 * @throws ObserverStorageFailureException
	 */
	#[McpTool(
		toolSetCode: 'bizproc_rest',
		descriptionOverride: 'Remove users (userIds) from the observers of a business process (workflow);'
			. ' non-observers are ignored.',
	)]
	public function deleteAction(ObserverChangeRequest $request): ObserverChangeResponse
	{
		[$workflowId, $userIds] = $this->readChangeInput();

		return (new WorkflowObserverRestAdapter())->delete($workflowId, $userIds, $this->getCurrentUserId());
	}

	/**
	 * @restMethod bizproc.workflow.observer.set
	 * @throws AccessDeniedException
	 * @throws ObserverRestException
	 * @throws ObserverStorageFailureException
	 */
	#[McpTool(
		toolSetCode: 'bizproc_rest',
		descriptionOverride: 'Replace the whole set of observers of a business process (workflow) with userIds:'
			. ' observers not in userIds are removed, missing ones are added. To remove all observers, use delete.',
	)]
	public function setAction(ObserverChangeRequest $request): ObserverChangeResponse
	{
		[$workflowId, $userIds] = $this->readChangeInput();

		return (new WorkflowObserverRestAdapter())->set($workflowId, $userIds, $this->getCurrentUserId());
	}

	protected function checkFeature(): void
	{
		if (!WorkflowObserversFeature::isEnabled())
		{
			throw ObserverRestException::featureDisabled();
		}
	}

	/**
	 * @return array{0: string, 1: list<int>}
	 * @throws ObserverRestException
	 */
	private function readChangeInput(): array
	{
		$json = $this->getJson();
		$validator = new ObserverInputValidator();

		return [$validator->workflowId($json), $validator->userIds($json)];
	}

	private function getJson(): array
	{
		return $this->getRequest()->getJsonList()->getValues();
	}

	private function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}
}
