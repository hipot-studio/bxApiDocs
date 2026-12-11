<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template\Relation;

use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\GroupDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TaskDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\TaskCollection;

class RelatedTaskDtoMapper
{
	public function mapToDtoCollection(TaskCollection $collection, ?Request $request = null): DtoCollection
	{
		$result = new DtoCollection(TaskDto::class);

		foreach ($collection as $task)
		{
			$result->add($this->mapToDto($task, $request));
		}

		return $result;
	}

	public function mapToDto(Task $task, ?Request $request = null): TaskDto
	{
		$dto = new TaskDto();
		$selected = $request?->select?->getList(true) ?? [];

		$dto->id = $task->id;
		$this->fill($dto, $selected, 'title', $task->title);
		$this->fill($dto, $selected, 'responsibleId', $task->responsible?->id);
		$this->fill($dto, $selected, 'deadline', $this->mapDate($task->deadlineTs));
		$this->fill($dto, $selected, 'status', $task->status?->value);
		$this->fill($dto, $selected, 'groupId', $task->group?->id);
		$this->fill($dto, $selected, 'allowsChangeDeadline', $task->allowsChangeDeadline);
		$this->fill($dto, $selected, 'activity', $this->mapDate($task->activityTs));
		$this->fill($dto, $selected, 'changed', $this->mapDate($task->changedTs));

		if ($this->isSelected($selected, 'responsible') || $request?->getRelation('responsible') !== null)
		{
			$dto->responsible = UserDto::fromEntity(
				$task->responsible,
				$request?->getRelation('responsible')?->getRequest(),
			);
		}

		if ($this->isSelected($selected, 'group') || $request?->getRelation('group') !== null)
		{
			$dto->group = GroupDto::fromEntity(
				$task->group,
				$request?->getRelation('group')?->getRequest(),
			);
		}

		return $dto;
	}

	private function mapDate(?int $timestamp): ?DateTime
	{
		return $timestamp === null ? null : DateTime::createFromTimestamp($timestamp);
	}

	private function fill(TaskDto $dto, array $selected, string $field, mixed $value): void
	{
		if ($this->isSelected($selected, $field))
		{
			$dto->{$field} = $value;
		}
	}

	private function isSelected(array $selected, string $field): bool
	{
		return $selected === [] || in_array($field, $selected, true);
	}
}
