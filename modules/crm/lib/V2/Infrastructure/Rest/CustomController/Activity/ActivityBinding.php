<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity\ActivityBindingListMapper;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\ActivityBindingRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\ListActivityBindingRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\MoveActivityBindingRequest;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding as BindingEntity;
use Bitrix\Crm\V2\Public\Command\Activity\AbstractActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\BindActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\MoveActivityBindingCommand;
use Bitrix\Crm\V2\Public\Command\Activity\UnbindActivityCommand;
use Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Schema\CheckEnabledProvider;

/**
 * `crm.activity.binding.bind|unbind|move|list`: the CRM objects one activity is bound to.
 *
 * Every action answers the set of the bindings as it stands after it, as far as the user may read the owners: a
 * binding to an owner the user may not read stays stored and is left out of the answer. A write answers the set its
 * command stored, narrowed by {@see ActivityProvider::readableBindings()}, and does not ask whether the activity is
 * still readable: the command has checked the right to write it. A write that changes nothing is a success too and
 * answers the set as it was. A list reads the set on behalf of the user, which the provider narrows the same way.
 */
final class ActivityBinding extends AbstractActivityWriteController
{
	/** @var \Closure(int $userId, int $activityId): Result */
	private \Closure $bindingReader;

	/** @var \Closure(int $userId, BindingEntity[] $set): BindingEntity[] */
	private \Closure $bindingFilter;

	private ActivityBindingListMapper $mapper;

	/**
	 * @param (\Closure(int $userId, int $activityId): Result)|null $bindingReader reads the bindings of the
	 *        activity on behalf of the user for the list, {@see ActivityProvider::getBindings()} by default.
	 * @param (\Closure(int $userId, BindingEntity[] $set): BindingEntity[])|null $bindingFilter keeps of the set a
	 *        write stored the bindings the user may read, {@see ActivityProvider::readableBindings()} by default.
	 */
	public function __construct(
		?Request $request = null,
		?CheckEnabledProvider $availability = null,
		?\Closure $commandRunner = null,
		?\Closure $bindingReader = null,
		?\Closure $bindingFilter = null,
	)
	{
		parent::__construct($request, $availability, $commandRunner);

		$this->bindingReader = $bindingReader
			?? static fn(int $userId, int $activityId): Result
				=> (new ActivityProvider($userId))->getBindings($activityId)
		;
		$this->bindingFilter = $bindingFilter
			?? static fn(int $userId, array $set): array
				=> (new ActivityProvider($userId))->readableBindings($set)
		;
		$this->mapper = new ActivityBindingListMapper();
	}

	#[McpTool]
	public function bindAction(ActivityBindingRequest $request, CurrentUser $currentUser): ListResponse
	{
		$userId = (int)$currentUser->getId();
		$command = new BindActivityCommand(
			$request->activityId,
			$request->parent->getEntityTypeId(),
			$request->parent->getEntityId(),
			$userId,
		);
		return $this->storedBindingsOf($userId, $this->perform($command, $request->activityId));
	}

	#[McpTool]
	public function unbindAction(ActivityBindingRequest $request, CurrentUser $currentUser): ListResponse
	{
		$userId = (int)$currentUser->getId();
		$command = new UnbindActivityCommand(
			$request->activityId,
			$request->parent->getEntityTypeId(),
			$request->parent->getEntityId(),
			$userId,
		);
		return $this->storedBindingsOf($userId, $this->perform($command, $request->activityId));
	}

	#[McpTool]
	public function moveAction(MoveActivityBindingRequest $request, CurrentUser $currentUser): ListResponse
	{
		$userId = (int)$currentUser->getId();
		$command = new MoveActivityBindingCommand(
			$request->activityId,
			$request->from->getEntityTypeId(),
			$request->from->getEntityId(),
			$request->to->getEntityTypeId(),
			$request->to->getEntityId(),
			$userId,
		);
		return $this->storedBindingsOf($userId, $this->perform($command, $request->activityId));
	}

	#[McpTool]
	public function listAction(ListActivityBindingRequest $request, CurrentUser $currentUser): ListResponse
	{
		return $this->bindingsOf((int)$currentUser->getId(), $request->filter->getActivityId());
	}

	protected function getMethodName(Action $action): string
	{
		return 'crm.activity.binding.' . mb_strtolower($action->getName());
	}

	private function storedBindingsOf(int $userId, Result $result): ListResponse
	{
		$stored = $result->getData()[AbstractActivityCommand::DATA_BINDINGS] ?? [];

		return new ListResponse($this->mapper->map(($this->bindingFilter)($userId, $stored)));
	}

	private function bindingsOf(int $userId, int $activityId): ListResponse
	{
		$result = ($this->bindingReader)($userId, $activityId);
		if (!$result->isSuccess())
		{
			throw static::refusalOf($result, $activityId);
		}

		return new ListResponse($this->mapper->map($result->getData()[ActivityProvider::DATA_BINDINGS] ?? []));
	}
}
