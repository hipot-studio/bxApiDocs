<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller\Response\CheckList;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

class SaveCheckListResponse implements Arrayable
{
	public function __construct(
		private readonly Result $result,
		private readonly int $taskId,
		private readonly int $userId,
		private readonly CheckListProvider $checkListProvider,
	)
	{

	}

	public function toArray(): array
	{
		if ((bool)$this->result->getDataByKey('conflict'))
		{
			/** @var Entity\CheckList $conflictCheckList */
			$conflictCheckList = $this->result->getDataByKey('conflictCheckList');
			$conflictRevision = (string)$this->result->getDataByKey('conflictRevision');

			return [
				'status' => 'conflict',
				'revision' => $conflictRevision,
				'checklist' => $conflictCheckList->toArray(),
			];
		}

		$savedCheckList = $this->checkListProvider->getByEntity(
			$this->taskId,
			$this->userId,
			Entity\CheckList\Type::Task,
			$this->getNodeIdByServerId(),
		);

		return [
			'status' => 'success',
			'revision' => (string)$this->result->getDataByKey('revision'),
			'checklist' => $savedCheckList->toArray(),
		];
	}

	private function getNodeIdByServerId(): array
	{
		$nodeIdByServerId = [];
		foreach (($this->result->getObject()?->checklist ?? []) as $mergedItem)
		{
			$serverId = (int)($mergedItem['id'] ?? 0);
			$nodeId = (string)($mergedItem['nodeId'] ?? '');
			if ($serverId > 0 && $nodeId !== '')
			{
				$nodeIdByServerId[$serverId] = $nodeId;
			}
		}

		return $nodeIdByServerId;
	}
}
