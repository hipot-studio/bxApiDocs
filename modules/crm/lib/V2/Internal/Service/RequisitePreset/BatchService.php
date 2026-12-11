<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\RequisitePreset;

use Bitrix\Crm\EntityPreset;
use Bitrix\Main;

final class BatchService
{
	private const BATCH_SIZE = 20;

	public function __construct(
		private readonly ?EntityPreset $preset = null,
		private readonly ?BatchSessionStore $store = null,
		private readonly ?\Closure $selectedRowsReader = null,
	)
	{
	}

	public function run(int $userId, string $stage, array $payload, callable $update): Main\Result
	{
		$allowedKeys = match ($stage)
		{
			'prepare' => ['PROCESS_TOKEN', 'operation', 'scope', 'ids', 'fieldsJson'],
			'process' => ['PROCESS_TOKEN', 'step'],
			'cancel', 'finalize' => ['PROCESS_TOKEN'],
			default => null,
		};
		if ($allowedKeys === null || array_diff(array_keys($payload), $allowedKeys) !== [])
		{
			return $this->error('INVALID_ARGUMENT');
		}
		$token = $payload['PROCESS_TOKEN'] ?? null;
		if (!is_string($token) || strlen($token) > 128 || preg_match('/^[A-Za-z0-9_-]+$/D', $token) !== 1)
		{
			return $this->error('INVALID_ARGUMENT');
		}
		$store = $this->store ?? new BatchSessionStore();
		if (!$store->isAvailable())
		{
			return $this->error('PROCESS_STORAGE_UNAVAILABLE');
		}
		if ($stage === 'prepare')
		{
			return $this->prepare($store, $userId, $token, $payload);
		}
		$state = $store->load($userId, $token);
		if ($state === null)
		{
			return $this->error('PROCESS_EXPIRED');
		}
		if ($stage === 'process')
		{
			return $this->process($store, $userId, $token, $state, $payload, $update);
		}
		if ($stage === 'cancel')
		{
			if ($state['status'] === 'PROGRESS')
			{
				$state['status'] = 'COMPLETED';
				$state['canceled'] = true;
				$state['lastResponse'] = $this->response($state, $state['lastResponse']['STEP'] ?? null,
					$state['lastResponse']['ERRORS'] ?? []);
				$store->save($userId, $token, $state);
			}
			return $this->success($state['lastResponse']);
		}
		if ($stage === 'finalize')
		{
			if ($state['status'] === 'PROGRESS')
			{
				return $this->error('PROCESS_NOT_COMPLETED');
			}
			unset($state['ids'], $state['fields']);
			$store->save($userId, $token, $state);
			return $this->success($state['lastResponse']);
		}
		return $this->error('INVALID_ARGUMENT');
	}

	private function prepare(BatchSessionStore $store, int $userId, string $token, array $payload): Main\Result
	{
		$normalized = $this->normalizePayload($payload);
		if ($normalized === null)
		{
			return $this->error('INVALID_ARGUMENT');
		}
		$hash = hash('sha256', (string)json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$existing = $store->load($userId, $token);
		if ($existing !== null)
		{
			return $existing['payloadHash'] === $hash
				? $this->success($existing['lastResponse']) : $this->error('PROCESS_PAYLOAD_CONFLICT');
		}
		$preset = $this->preset ?? EntityPreset::getSingleInstance();
		$maxId = 0;
		$total = count($normalized['ids']);
		if ($normalized['scope'] === 'all')
		{
			$maxId = (int)($preset->getList([
				'filter' => ['=ENTITY_TYPE_ID' => EntityPreset::Requisite],
				'select' => ['ID'],
				'order' => ['ID' => 'DESC'],
				'limit' => 1,
			])->fetch()['ID'] ?? 0);
			$total = $preset->getCountByFilter([
				'=ENTITY_TYPE_ID' => EntityPreset::Requisite,
				'<=ID' => $maxId,
			]);
		}
		$state = [
			'operation' => $normalized['operation'], 'scope' => $normalized['scope'],
			'ids' => $normalized['ids'], 'fields' => $normalized['fields'],
			'maxId' => $maxId, 'lastId' => 0, 'offset' => 0, 'initialTotal' => (int)$total,
			'processed' => 0, 'succeeded' => 0, 'failed' => 0, 'nextStep' => 0,
			'payloadHash' => $hash, 'status' => $total === 0 ? 'COMPLETED' : 'PROGRESS',
			'canceled' => false, 'aborted' => false,
		];
		$state['lastResponse'] = $this->response($state, null, []);
		$store->save($userId, $token, $state);
		return $this->success($state['lastResponse']);
	}

	private function process(BatchSessionStore $store, int $userId, string $token, array $state,
		array $payload, callable $update): Main\Result
	{
		$step = $this->parseInteger($payload['step'] ?? null, true);
		if ($step === null)
		{
			return $this->error('INVALID_ARGUMENT');
		}
		if ($state['status'] !== 'PROGRESS')
		{
			return $this->success($state['lastResponse']);
		}
		if ($step === $state['nextStep'] - 1)
		{
			return $this->success($state['lastResponse']);
		}
		if ($step !== $state['nextStep'])
		{
			return $this->error('PROCESS_STEP_CONFLICT');
		}
		$preset = $this->preset ?? EntityPreset::getSingleInstance();
		$rows = null;
		if ($state['scope'] === 'selected')
		{
			$ids = array_slice($state['ids'], $state['offset'], self::BATCH_SIZE);
			if (get_class($preset) === EntityPreset::class && $ids !== [])
			{
				try
				{
					$rows = $this->selectedRowsReader !== null
						? ($this->selectedRowsReader)($preset, $ids)
						: $this->getRows($preset, $ids);
				}
				catch (\Throwable)
				{
					$state['processed']++;
					$state['failed']++;
					$state['offset']++;
					$state['aborted'] = true;
					$state['status'] = 'COMPLETED';
					$state['nextStep']++;
					$state['lastResponse'] = $this->response($state, $step, [[
						'id' => $ids[0], 'code' => 'PRESET_OPERATION_FAILED', 'message' => '',
					]]);
					$store->save($userId, $token, $state);

					return $this->success($state['lastResponse']);
				}
			}
		}
		elseif (get_class($preset) === EntityPreset::class)
		{
			$rows = $this->nextRows($preset, $state['lastId'], $state['maxId']);
			$ids = array_keys($rows);
		}
		else
		{
			$ids = $this->nextIds($preset, $state['lastId'], $state['maxId']);
		}
		$errors = [];
		foreach ($ids as $id)
		{
			$failure = null;
			try
			{
				$row = $rows === null ? $preset->getById($id) : ($rows[$id] ?? null);
				if (!is_array($row) || (int)$row['ENTITY_TYPE_ID'] !== EntityPreset::Requisite)
				{
					$failure = 'PRESET_NOT_FOUND';
				}
				elseif ($state['operation'] === 'delete')
				{
					$result = $preset->delete($id, ['REQUIRE_EXISTING' => true]);
					if (!$result->isSuccess())
					{
						$errorCode = (int)$result->getErrors()[0]->getCode();
						$failure = match ($errorCode)
						{
							EntityPreset::ERR_DELETE_PRESET_USED => 'PRESET_DELETE_BLOCKED',
							EntityPreset::ERR_PRESET_NOT_FOUND => 'PRESET_NOT_FOUND',
							default => 'PRESET_OPERATION_FAILED',
						};
					}
				}
				else
				{
					$failure = $update($id, $state['fields'][$id], $row);
				}
			}
			catch (\Throwable)
			{
				$failure = 'PRESET_OPERATION_FAILED';
				$state['aborted'] = true;
			}
			$state['processed']++;
			$state[$failure === null ? 'succeeded' : 'failed']++;
			if ($failure !== null)
			{
				$entry = ['id' => $id, 'code' => is_array($failure) ? $failure['code'] : $failure,
					'message' => ''];
				if (is_array($failure) && isset($failure['field']))
				{
					$entry['field'] = $failure['field'];
				}
				$errors[] = $entry;
			}
			if ($state['scope'] === 'selected')
			{
				$state['offset']++;
			}
			else
			{
				$state['lastId'] = $id;
			}
			if ($state['aborted'])
			{
				break;
			}
		}
		if ($state['aborted'] || ($state['scope'] === 'selected' && $state['offset'] >= count($state['ids']))
			|| ($state['scope'] === 'all' && count($ids) < self::BATCH_SIZE))
		{
			$state['status'] = 'COMPLETED';
		}
		$state['nextStep']++;
		$state['lastResponse'] = $this->response($state, $step, $errors);
		$store->save($userId, $token, $state);
		return $this->success($state['lastResponse']);
	}

	private function getRows(EntityPreset $preset, array $ids): array
	{
		$result = $preset->getList([
			'filter' => ['@ID' => $ids],
			'select' => ['ID', 'ENTITY_TYPE_ID', 'NAME', 'ACTIVE', 'SORT'],
		]);
		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[(int)$row['ID']] = $row;
		}

		return $rows;
	}

	private function nextRows(EntityPreset $preset, int $lastId, int $maxId): array
	{
		$result = $preset->getList([
			'filter' => ['=ENTITY_TYPE_ID' => EntityPreset::Requisite, '>ID' => $lastId, '<=ID' => $maxId],
			'select' => ['ID', 'ENTITY_TYPE_ID'],
			'order' => ['ID' => 'ASC'],
			'limit' => self::BATCH_SIZE,
		]);
		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[(int)$row['ID']] = $row;
		}

		return $rows;
	}

	private function nextIds(EntityPreset $preset, int $lastId, int $maxId): array
	{
		$rows = $preset->getList([
			'filter' => ['=ENTITY_TYPE_ID' => EntityPreset::Requisite, '>ID' => $lastId, '<=ID' => $maxId],
			'select' => ['ID'], 'order' => ['ID' => 'ASC'], 'limit' => self::BATCH_SIZE,
		]);
		$ids = [];
		while ($row = $rows->fetch())
		{
			$ids[] = (int)$row['ID'];
		}
		return $ids;
	}

	private function normalizePayload(array $payload): ?array
	{
		$operation = $payload['operation'] ?? null;
		$scope = $payload['scope'] ?? null;
		$ids = $payload['ids'] ?? [];
		if (!in_array($operation, ['edit', 'delete'], true) || !in_array($scope, ['selected', 'all'], true)
			|| !is_array($ids) || !array_is_list($ids) || array_diff(array_keys($payload),
				['PROCESS_TOKEN', 'operation', 'scope', 'ids', 'fieldsJson']) !== [])
		{
			return null;
		}
		if ($scope === 'all' && ($operation !== 'delete' || $ids !== []))
		{
			return null;
		}
		$normalizedIds = [];
		foreach ($ids as $id)
		{
			$value = $this->parseInteger($id);
			if ($value === null)
			{
				return null;
			}
			$normalizedIds[$value] = $value;
		}
		sort($normalizedIds, SORT_NUMERIC);
		if ($scope === 'selected' && $normalizedIds === [])
		{
			return null;
		}
		$fields = [];
		if ($operation === 'edit')
		{
			if (!is_string($payload['fieldsJson'] ?? null))
			{
				return null;
			}
			if ($this->hasDuplicateFieldIds($payload['fieldsJson']))
			{
				return null;
			}
			try
			{
				$decoded = json_decode($payload['fieldsJson'], false, 512, JSON_THROW_ON_ERROR);
			}
			catch (\JsonException)
			{
				return null;
			}
			if (!$decoded instanceof \stdClass || count((array)$decoded) !== count($normalizedIds))
			{
				return null;
			}
			foreach ($decoded as $key => $patch)
			{
				$id = $this->parseInteger((string)$key);
				if ($id === null || !in_array($id, $normalizedIds, true) || isset($fields[$id])
					|| !$patch instanceof \stdClass || (array)$patch === []
					|| array_diff(array_keys((array)$patch), ['NAME', 'ACTIVE', 'SORT']) !== [])
				{
					return null;
				}
				$fields[$id] = (array)$patch;
				ksort($fields[$id]);
			}
			ksort($fields, SORT_NUMERIC);
		}
		elseif (array_key_exists('fieldsJson', $payload))
		{
			return null;
		}
		return ['operation' => $operation, 'scope' => $scope, 'ids' => array_values($normalizedIds),
			'fields' => $fields];
	}

	private function hasDuplicateFieldIds(string $json): bool
	{
		$depth = 0;
		$inString = false;
		$escaped = false;
		$start = 0;
		$ids = [];
		for ($index = 0, $length = strlen($json); $index < $length; $index++)
		{
			$character = $json[$index];
			if ($inString)
			{
				if ($escaped)
				{
					$escaped = false;
				}
				elseif ($character === '\\')
				{
					$escaped = true;
				}
				elseif ($character === '"')
				{
					$inString = false;
					if ($depth === 1)
					{
						$key = json_decode(substr($json, $start, $index - $start + 1));
						$id = $this->parseInteger($key);
						if ($id !== null)
						{
							if (isset($ids[$id]))
							{
								return true;
							}
							$ids[$id] = true;
						}
					}
				}
				continue;
			}
			if ($character === '"')
			{
				$inString = true;
				$start = $index;
			}
			elseif ($character === '{')
			{
				$depth++;
			}
			elseif ($character === '}')
			{
				$depth--;
			}
		}
		return false;
	}

	private function parseInteger(mixed $value, bool $allowZero = false): ?int
	{
		if (!is_int($value) && (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1))
		{
			return null;
		}
		$digits = ltrim((string)$value, '0');
		$digits = $digits === '' ? '0' : $digits;
		if (strlen($digits) > 10 || (strlen($digits) === 10 && strcmp($digits, '2147483647') > 0))
		{
			return null;
		}
		$id = (int)$digits;
		return $id > 0 || ($allowZero && $id === 0) ? $id : null;
	}

	private function response(array $state, ?int $step, array $errors): array
	{
		$data = [
			'STATUS' => $state['status'], 'STEP' => $step, 'NEXT_STEP' => $state['nextStep'],
			'PROCESSED_ITEMS' => $state['processed'], 'TOTAL_ITEMS' => $state['initialTotal'],
			'SUCCEEDED_ITEMS' => $state['succeeded'], 'FAILED_ITEMS' => $state['failed'],
			'ERRORS' => $errors, 'FINALIZE' => $state['status'] === 'COMPLETED',
			'CANCELED' => $state['canceled'], 'ABORTED' => $state['aborted'], 'SUMMARY' => '',
		];
		if ($state['status'] === 'PROGRESS')
		{
			$data['NEXT_ACTION'] = 'process';
		}
		return $data;
	}

	private function success(array $data): Main\Result
	{
		return (new Main\Result())->setData($data);
	}

	private function error(string $code): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error('', $code));
	}
}
