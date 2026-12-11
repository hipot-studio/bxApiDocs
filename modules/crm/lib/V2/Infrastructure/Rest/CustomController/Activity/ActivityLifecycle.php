<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\CompleteActivityRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\DeleteActivityRequest;
use Bitrix\Crm\V2\Public\Command\Activity\CompleteActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\DeleteActivityCommand;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\UpdateResponse;

/**
 * `crm.activity.delete`, `crm.activity.complete` and `crm.activity.uncomplete`: one activity by its identifier,
 * whatever it is bound to.
 *
 * An activity that does not exist and one the user may not touch get the same answer, the standard not found of
 * REST; the record of a call of the telephony is deleted by an administrator of one of its types only.
 */
final class ActivityLifecycle extends AbstractActivityWriteController
{
	#[McpTool]
	public function deleteAction(DeleteActivityRequest $request, CurrentUser $currentUser): DeleteResponse
	{
		$this->perform(new DeleteActivityCommand($request->id, (int)$currentUser->getId()), $request->id);

		return new DeleteResponse(true);
	}

	#[McpTool]
	public function completeAction(CompleteActivityRequest $request, CurrentUser $currentUser): UpdateResponse
	{
		$this->perform(new CompleteActivityCommand($request->id, true, (int)$currentUser->getId()), $request->id);

		return new UpdateResponse(true);
	}

	#[McpTool]
	public function uncompleteAction(CompleteActivityRequest $request, CurrentUser $currentUser): UpdateResponse
	{
		$this->perform(new CompleteActivityCommand($request->id, false, (int)$currentUser->getId()), $request->id);

		return new UpdateResponse(true);
	}

	protected function getMethodName(Action $action): string
	{
		return 'crm.activity.' . mb_strtolower($action->getName());
	}
}
