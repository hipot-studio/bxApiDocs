<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Query;

use Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto\Mapping\ScheduledTaskMapper;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto\ScheduledTaskOrmFilterDto;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRunRepository;
use Bitrix\Rest\V3\Data\OrmRepository;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;

final class ScheduledTaskQueryService
{
	private const DEFAULT_SELECT = [
		'ID',
		'TITLE',
		'PROMPT',
		'SCHEDULE_TYPE',
		'SCHEDULE_DATA',
		'TIMEZONE',
		'DELIVERY_MODE',
		'DELIVERY_CHAT_ID',
		'STATUS',
		'VERSION',
		'NEXT_EXEC_AT',
		'CREATED_AT',
		'UPDATED_AT',
		'LAST_SUCCESS_AT',
	];

	// a page of tasks must not pull a state blob per row unless the client asks for it
	private const EXPLICIT_SELECT_ONLY = ['state'];

	private const SELECT_MAP = [
		'id' => ['ID'],
		'title' => ['TITLE'],
		'prompt' => ['PROMPT'],
		'schedule' => ['SCHEDULE_TYPE', 'SCHEDULE_DATA', 'TIMEZONE'],
		'deliveryMode' => ['DELIVERY_MODE'],
		'deliveryChatId' => ['DELIVERY_CHAT_ID'],
		'status' => ['STATUS'],
		'version' => ['VERSION'],
		'nextExecAt' => ['NEXT_EXEC_AT'],
		'createdAt' => ['CREATED_AT'],
		'updatedAt' => ['UPDATED_AT'],
		'lastRun' => ['ID'],
		'state' => ['STATE'],
		'lastSuccessAt' => ['LAST_SUCCESS_AT'],
	];

	private ScheduledTaskMapper $mapper;
	private ScheduledTaskRunRepository $runRepository;

	public function __construct(
		?ScheduledTaskMapper $mapper = null,
		?ScheduledTaskRunRepository $runRepository = null,
	)
	{
		$this->mapper = $mapper ?? new ScheduledTaskMapper();
		$this->runRepository = $runRepository ?? new ScheduledTaskRunRepository();
	}

	public function list(int $userId, ListRequest $request): DtoCollection
	{
		$fields = $request->select?->getList() ?? [];
		$query = (new OrmRepository(ScheduledTaskOrmFilterDto::class))->getQuery(
			null,
			$request->filter,
			$request->order,
			$request->pagination,
		);
		$query
			->setSelect($this->resolveSelect($fields))
			->where('USER_ID', $userId)
			->whereNot('STATUS', TaskStatus::Cancelled->value)
		;
		if ($request->order === null)
		{
			$query->setOrder([
				'UPDATED_AT' => 'DESC',
				'ID' => 'DESC',
			]);
		}

		$rows = $query->fetchAll();
		if ($fields === [] || in_array('lastRun', $fields, true))
		{
			$latestRuns = $this->runRepository->findLatestByTaskIds(array_column($rows, 'ID'));
			foreach ($rows as &$row)
			{
				$row['LAST_RUN'] = $latestRuns[(int)$row['ID']] ?? null;
			}
			unset($row);
		}

		return $this->mapper->mapCollection($rows, $fields === [] ? $this->getDefaultFields() : $fields);
	}

	private function getDefaultFields(): array
	{
		return array_values(array_diff(array_keys(self::SELECT_MAP), self::EXPLICIT_SELECT_ONLY));
	}

	private function resolveSelect(array $fields): array
	{
		if ($fields === [])
		{
			return self::DEFAULT_SELECT;
		}

		$select = [];
		foreach ($fields as $field)
		{
			$select = [...$select, ...(self::SELECT_MAP[$field] ?? [])];
		}

		return array_values(array_unique($select));
	}
}
