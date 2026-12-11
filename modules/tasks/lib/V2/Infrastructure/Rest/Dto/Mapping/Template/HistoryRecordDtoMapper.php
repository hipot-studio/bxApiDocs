<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template;

use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\Tasks\Internals\SystemLogTable;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\History\ErrorDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\History\EventType;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\HistoryRecordDto;
use Bitrix\Tasks\V2\Internal\Entity\SystemHistoryLog;
use Bitrix\Tasks\V2\Internal\Entity\SystemHistoryLogCollection;
use Bitrix\Tasks\V2\Internal\Service\Grid\SystemHistory\Service\TaskIdUtilityService;

class HistoryRecordDtoMapper
{
	public function __construct(
		private readonly TaskIdUtilityService $taskIdUtilityService = new TaskIdUtilityService(),
	)
	{
	}

	public function mapToDto(
		SystemHistoryLog $log,
		int $templateId,
		?Request $request = null,
	): HistoryRecordDto
	{
		$dto = new HistoryRecordDto();
		$select = $this->getSelectedFields($request);

		if ($this->isSelected($select, 'id'))
		{
			$dto->id = $log->id;
		}
		if ($this->isSelected($select, 'templateId'))
		{
			$dto->templateId = $templateId;
		}
		if ($this->isSelected($select, 'type'))
		{
			$dto->type = match ($log->type)
			{
				SystemLogTable::TYPE_MESSAGE => EventType::Message->value,
				SystemLogTable::TYPE_ERROR => EventType::Error->value,
				default => null,
			};
		}
		if ($this->isSelected($select, 'created'))
		{
			$dto->created = $log->createdDateTs === null
				? null
				: DateTime::createFromTimestamp($log->createdDateTs);
		}
		if ($this->isSelected($select, 'message'))
		{
			$dto->message = $log->message;
		}
		if ($this->isSelected($select, 'relatedTaskId'))
		{
			$dto->relatedTaskId = $this->taskIdUtilityService->unpackId($log->message);
		}
		if ($this->isSelected($select, 'errors'))
		{
			$dto->errors = $this->mapErrors(
				$log->errors ?? [],
				$this->getNestedSelectedFields($request, 'errors'),
			);
		}

		return $dto;
	}

	public function mapToDtoCollection(
		SystemHistoryLogCollection $collection,
		int $templateId,
		Request $request,
	): DtoCollection
	{
		$dtoCollection = new DtoCollection(HistoryRecordDto::class);

		foreach ($collection as $log)
		{
			$dtoCollection->add($this->mapToDto($log, $templateId, $request));
		}

		return $dtoCollection;
	}

	private function mapErrors(array $errors, ?array $selected): DtoCollection
	{
		$collection = new DtoCollection(ErrorDto::class);
		foreach ($errors as $error)
		{
			if (!is_array($error))
			{
				continue;
			}

			$dto = new ErrorDto();
			if ($this->isNestedSelected($selected, 'code'))
			{
				$dto->code = isset($error['CODE']) ? (string)$error['CODE'] : null;
			}
			if ($this->isNestedSelected($selected, 'message'))
			{
				$dto->message = isset($error['MESSAGE']) ? (string)$error['MESSAGE'] : null;
			}
			$collection->add($dto);
		}

		return $collection;
	}

	private function isSelected(array $select, string $field): bool
	{
		return $select === [] || in_array($field, $select, true);
	}

	private function getSelectedFields(?Request $request): array
	{
		$select = $request?->select;
		if (!$select instanceof SelectStructure)
		{
			return [];
		}

		$fields = [];
		foreach ($select->getStructuredList() as $selectedField => $value)
		{
			$name = is_string($selectedField) ? $selectedField : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return $fields;
	}

	private function getNestedSelectedFields(?Request $request, string $field): ?array
	{
		$select = $request?->select;
		if (!$select instanceof SelectStructure)
		{
			return null;
		}

		$nested = $select->getStructuredList()[$field] ?? null;
		if (!is_array($nested))
		{
			return null;
		}

		$fields = [];
		foreach ($nested as $nestedField => $value)
		{
			$name = is_string($nestedField) ? $nestedField : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return $fields;
	}

	private function isNestedSelected(?array $selected, string $field): bool
	{
		return $selected === null || $selected === [] || in_array($field, $selected, true);
	}
}
