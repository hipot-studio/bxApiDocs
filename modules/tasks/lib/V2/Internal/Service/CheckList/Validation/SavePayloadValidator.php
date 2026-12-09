<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Validation;

use Bitrix\Main\Validation\ValidationError;
use Bitrix\Main\Validation\ValidationException;
use Bitrix\Tasks\V2\Internal\Entity\CheckList\Type;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\CheckListMapper;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Prepare\Save\CheckListEntityFieldService;

class SavePayloadValidator
{
	public function __construct(
		private readonly CheckListEntityFieldService $fieldsService,
		private readonly CheckListMapper $checkListMapper,
	)
	{
	}

	public function validate(?array $items, int $taskId, bool $strictV2 = false): array
	{
		if (!$strictV2)
		{
			return $this->fieldsService->prepare($items ?? [], $taskId, Type::Task);
		}

		if ($items === null || !array_is_list($items))
		{
			$this->reject('Checklist must be a list.');
		}

		$nodeIds = [];
		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				$this->reject('Checklist item must be an object.');
			}

			$nodeId = $item['nodeId'] ?? null;
			if (!is_string($nodeId) && !is_int($nodeId) && !is_float($nodeId))
			{
				$this->reject('Checklist item nodeId is required.');
			}

			$nodeKey = is_float($nodeId) ? (int)$nodeId : $nodeId;
			if (trim((string)$nodeId) === '' || isset($nodeIds[$nodeKey]))
			{
				$this->reject('Checklist item nodeId is empty or duplicated.');
			}

			$nodeIds[$nodeKey] = true;
		}

		$prepared = $this->fieldsService->prepare($items, $taskId, Type::Task, strictV2: true);
		$nodes = $this->checkListMapper->mapToNodes($prepared);
		$mapped = $nodes->toArray();

		if (count($mapped) !== count($items) || array_keys($mapped) !== array_keys($nodeIds))
		{
			$this->reject('Checklist items were lost during preparation.');
		}

		return $prepared;
	}

	private function reject(string $message): never
	{
		throw new ValidationException([new ValidationError($message)]);
	}
}
