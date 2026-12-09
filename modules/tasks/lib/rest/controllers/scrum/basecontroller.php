<?php

namespace Bitrix\Tasks\Rest\Controllers\Scrum;

use ArrayAccess;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Error;
use Bitrix\Tasks\Rest\Controllers\Base;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Scrum\Service\EntityService;

/**
 * Fail-closed access gate of the scrum REST family: every action is a mutation and requires
 * the edit right in the project of the request, unless it is declared read-only or self-guarded.
 */
abstract class BaseController extends Base
{
	use UserTrait;

	/**
	 * Actions that only read, named as in the code.
	 *
	 * @return string[]
	 */
	abstract protected function getReadOnlyActions(): array;

	/**
	 * Project of the request for a mutating action, null when it cannot be resolved.
	 * The name always comes lowercased.
	 */
	abstract protected function resolveGroupId(string $actionName): ?int;

	/**
	 * Actions that pick the required right themselves and are not checked by the gate.
	 *
	 * @return string[]
	 */
	protected function getSelfGuardedActions(): array
	{
		return [];
	}

	protected function processBeforeAction(Action $action): bool
	{
		$actionName = mb_strtolower($action->getName());

		if (
			$this->containsAction($this->getReadOnlyActions(), $actionName)
			|| $this->containsAction($this->getSelfGuardedActions(), $actionName)
		)
		{
			return parent::processBeforeAction($action);
		}

		// The authentication prefilter runs after processBeforeAction(), so the gate cannot rely on an
		// acting user and must not read the entities of an unauthenticated request.
		if ($this->getUserId() <= 0)
		{
			return $this->denyAccess();
		}

		$groupId = $this->resolveGroupId($actionName);
		if ($groupId === null || $groupId <= 0)
		{
			return $this->denyAccess();
		}

		if (!$this->checkEditAccess($groupId))
		{
			return $this->denyAccess();
		}

		return parent::processBeforeAction($action);
	}

	/**
	 * Raw parameter value as the action binder will see it, before binding.
	 * The path supports nesting through a dot: `fields.sprintId`.
	 */
	protected function findSourceParameter(string $path): mixed
	{
		$keys = explode('.', $path);

		$value = $this->findRawParameter((string)array_shift($keys));

		foreach ($keys as $key)
		{
			if (!is_array($value) || !array_key_exists($key, $value))
			{
				return null;
			}

			$value = $value[$key];
		}

		return $value;
	}

	/**
	 * Backlog or sprint of the request, null when there is no such entity.
	 *
	 * The read goes through the cache of EntityService, which a resolver and its action share with
	 * every other reader of the request: the cache is dropped on every write of the entity, so in a
	 * sequential REST batch a call following `scrum.sprint.delete` is given nothing.
	 */
	protected function findEntity(int $entityId): ?EntityForm
	{
		if ($entityId <= 0)
		{
			return null;
		}

		$entity = (new EntityService())->getEntityById($entityId);

		return $entity->isEmpty() ? null : $entity;
	}

	/**
	 * Sprint of the request, null when the id belongs to a backlog or to nothing.
	 */
	protected function findSprint(int $sprintId): ?EntityForm
	{
		$sprint = $this->findEntity($sprintId);

		return $sprint?->getEntityType() === EntityForm::SPRINT_TYPE ? $sprint : null;
	}

	/**
	 * @param string[] $actionNames
	 */
	private function containsAction(array $actionNames, string $actionName): bool
	{
		return in_array($actionName, array_map('mb_strtolower', $actionNames), true);
	}

	private function findRawParameter(string $name): mixed
	{
		foreach ($this->getSourceParametersList() as $source)
		{
			if ($source instanceof ArrayAccess && $source->offsetExists($name))
			{
				return $source[$name];
			}

			if (is_array($source) && array_key_exists($name, $source))
			{
				return $source[$name];
			}
		}

		return null;
	}

	private function denyAccess(): bool
	{
		$this->errorCollection->add([new Error('Access denied')]);

		return false;
	}
}
