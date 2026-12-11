<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\CompleteActivityRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\DeleteActivityRequest;
use Bitrix\Crm\V2\Public\Command\Activity\CompleteActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\DeleteActivityCommand;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\UpdateResponse;

/**
 * `crm.{lead|deal|contact|company}.activity.delete|complete|uncomplete` and the same of `crm.smartprocess<id>`:
 * {@see ActivityLifecycle} in the context of the entity type of the route.
 *
 * An activity bound to no object of the type gets the answer of an activity that does not exist. The type is the
 * trusted one of the route and nothing else, as for {@see EntityActivity}.
 */
final class EntityActivityLifecycle extends AbstractActivityWriteController
{
	#[McpTool]
	public function deleteAction(
		DeleteActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): DeleteResponse
	{
		$command = new DeleteActivityCommand($request->id, (int)$currentUser->getId(), $entityType->getId());
		$this->perform($command, $request->id);

		return new DeleteResponse(true);
	}

	#[McpTool]
	public function completeAction(
		CompleteActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): UpdateResponse
	{
		$this->complete($request->id, true, $currentUser, $entityType);

		return new UpdateResponse(true);
	}

	#[McpTool]
	public function uncompleteAction(
		CompleteActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): UpdateResponse
	{
		$this->complete($request->id, false, $currentUser, $entityType);

		return new UpdateResponse(true);
	}

	protected function getMethodName(Action $action): string
	{
		$routeEntityTypeId = $this->getSourceParametersList()[0]['entityTypeId'] ?? null;
		$segment = is_int($routeEntityTypeId) && EntityActivity::isSupportedEntityTypeId($routeEntityTypeId)
			? mb_strtolower((string)EntityType::fromId($routeEntityTypeId)->getCode()) . '.'
			: ''
		;

		return 'crm.' . $segment . 'activity.' . mb_strtolower($action->getName());
	}

	/**
	 * Only the route names the type. Unlike the parent, a route without one does not fall back to the body:
	 * a type the client could name is a type it could substitute.
	 */
	protected function getEntityType(string $paramName = 'entityTypeId'): EntityType
	{
		$routeEntityTypeId = $this->getSourceParametersList()[0][$paramName] ?? null;
		if (!is_int($routeEntityTypeId) || !EntityActivity::isSupportedEntityTypeId($routeEntityTypeId))
		{
			throw new EntityNotFoundException(is_int($routeEntityTypeId) ? $routeEntityTypeId : 0);
		}

		return EntityType::fromId($routeEntityTypeId);
	}

	private function complete(int $id, bool $isCompleted, CurrentUser $currentUser, EntityType $entityType): void
	{
		$command = new CompleteActivityCommand($id, $isCompleted, (int)$currentUser->getId(), $entityType->getId());
		$this->perform($command, $id);
	}
}
