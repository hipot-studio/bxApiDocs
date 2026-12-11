<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tax;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Session\SessionInterface;
use Throwable;

Loc::loadMessages(__FILE__);

class VatGridBatchService
{
	private const SESSION_KEY = 'crm_vat_grid_batch_v1';
	private const GRID_ID = 'CRM_SETTINGS_HUB_VAT_GRID';
	private const TTL_SECONDS = 3600;
	private const MAX_OPERATIONS = 3;
	private const MAX_STORED_OPERATIONS = 64;
	private const MAX_SELECTED_IDS = 500;
	private const MAX_ERRORS = 20;
	private const MAX_TOKEN_LENGTH = 128;

	public function __construct(
		private readonly VatGridBatchRepository $repository,
		private readonly SessionInterface $session,
		private readonly int $pageSize = 50,
	)
	{
	}

	public function prepare(
		int $userId,
		string $gridId,
		string $token,
		string $kind,
		string $scope,
		array $ids,
		array $fields,
		int $stepNo,
	): Result
	{
		return $this->withLock($userId, $gridId, fn(): Result => $this->prepareUnlocked(
			$userId, $gridId, $token, $kind, $scope, $ids, $fields, $stepNo,
		));
	}

	private function prepareUnlocked(
		int $userId,
		string $gridId,
		string $token,
		string $kind,
		string $scope,
		array $ids,
		array $fields,
		int $stepNo,
	): Result
	{
		if (!$this->validIdentity($userId, $gridId, $token) || $stepNo !== 0 || $this->pageSize <= 0)
		{
			return $this->error('Invalid VAT batch request.', 'INVALID_REQUEST');
		}

		$normalized = $this->normalizePayload($kind, $scope, $ids, $fields);
		if ($normalized === null)
		{
			return $this->error('Invalid VAT batch request.', 'INVALID_REQUEST');
		}

		$operations = $this->getOperations();
		$key = $this->key($userId, $gridId, $token);
		if (isset($operations[$key]))
		{
			$operation = $operations[$key];
			if ($operation['payload_hash'] !== $this->payloadHash($normalized))
			{
				return $this->error('VAT batch token has different data.', 'CONFLICT');
			}

			return (new Result())->setData($operation['prepare_response']);
		}

		if ($this->activeCount($operations, $userId) >= self::MAX_OPERATIONS)
		{
			return $this->error('Too many VAT batch operations.', 'BUSY');
		}

		if (count($operations) >= self::MAX_STORED_OPERATIONS)
		{
			return $this->error('Too many VAT batch operations.', 'BUSY');
		}

		$maxId = $scope === 'all' ? $this->repository->getMaxId() : 0;
		$total = $scope === 'all' ? $this->repository->countUpTo($maxId) : count($normalized['ids']);
		$response = $this->response(0, $total, 0, 0, [], 'active', 1);
		$operations[$key] = [
			'user_id' => $userId,
			'payload_hash' => $this->payloadHash($normalized),
			'ids' => $normalized['ids'],
			'fields' => $normalized['fields'],
			'kind' => $kind,
			'scope' => $scope,
			'max_processed_id' => $maxId,
			'last_id' => 0,
			'index' => 0,
			'processed' => 0,
			'total' => $total,
			'successful' => 0,
			'failed' => 0,
			'errors' => [],
			'status' => 'active',
			'last_step' => 0,
			'in_progress_step' => null,
			'last_response' => $response,
			'prepare_response' => $response,
			'expires_at' => time() + self::TTL_SECONDS,
		];
		$this->saveOperations($operations);

		return (new Result())->setData($response);
	}

	public function process(int $userId, string $gridId, string $token, int $stepNo): Result
	{
		return $this->withLock($userId, $gridId, fn(): Result => $this->processUnlocked(
			$userId, $gridId, $token, $stepNo,
		));
	}

	private function processUnlocked(int $userId, string $gridId, string $token, int $stepNo): Result
	{
		if (!$this->validIdentity($userId, $gridId, $token) || $stepNo <= 0)
		{
			return $this->error('Invalid VAT batch request.', 'INVALID_REQUEST');
		}

		$operations = $this->getOperations();
		$key = $this->key($userId, $gridId, $token);
		if (!isset($operations[$key]))
		{
			return $this->error('VAT batch operation has expired.', 'NOT_FOUND');
		}

		$operation = $operations[$key];
		if ($operation['status'] !== 'active')
		{
			return $operation['status'] === 'denied'
				? $this->error('Access denied.', 'ACCESS_DENIED')
				: (new Result())->setData($operation['last_response']);
		}

		if ($stepNo === $operation['last_step'])
		{
			return (new Result())->setData($operation['last_response']);
		}
		if (($operation['in_progress_step'] ?? null) !== null)
		{
			return $this->error('Previous VAT batch step has an uncertain result.', 'STEP_UNCERTAIN');
		}
		if ($stepNo !== $operation['last_step'] + 1)
		{
			return $this->error('Unexpected VAT batch step.', 'STEP_CONFLICT');
		}

		$ids = $operation['scope'] === 'all'
			? $this->repository->getIdsAfter(
				$operation['last_id'],
				$operation['max_processed_id'],
				$this->pageSize,
			)
			: array_slice($operation['ids'], $operation['index'], $this->pageSize);
		if ($ids !== [])
		{
			$operation['in_progress_step'] = $stepNo;
			$operations[$key] = $operation;
			$this->saveOperations($operations);
			$this->session->save();
			$this->session->start();
			if (!$this->session->isStarted() || !$this->session->isAccessible())
			{
				return $this->error('VAT batch session is unavailable.', 'SESSION_UNAVAILABLE');
			}
		}

		if ($ids === [])
		{
			$operation['status'] = 'completed';
		}
		else
		{
			foreach ($ids as $id)
			{
				$id = (int)$id;
				if ($id <= $operation['last_id'] && $operation['scope'] === 'all')
				{
					return $this->error('Invalid VAT batch page.', 'INVALID_PAGE');
				}

				try
				{
					$rowResult = $operation['kind'] === 'delete'
						? $this->repository->delete($id)
						: $this->repository->update($id, $operation['fields'][$id]);
				}
				catch (Throwable $exception)
				{
					$rowResult = $this->error('VAT row could not be processed.', 'ROW_ERROR');
				}
				$operation['processed']++;
				$operation['index']++;
				$operation['last_id'] = $id;
				if ($rowResult->isSuccess())
				{
					$operation['successful']++;
				}
				else
				{
					$operation['failed']++;
					if (count($operation['errors']) < self::MAX_ERRORS)
					{
						$error = $rowResult->getErrors()[0] ?? new Error('VAT row failed.', 'ROW_ERROR');
						$operation['errors'][] = [
							'id' => $id,
							'code' => (string)$error->getCode(),
							'message' => Loc::getMessage('CRM_VAT_GRID_BATCH_ROW_ERROR')
								?: 'VAT row could not be processed.',
						];
					}
				}
			}

			if ($operation['scope'] === 'selected' && $operation['index'] >= count($operation['ids']))
			{
				$operation['status'] = 'completed';
			}
		}

		$operation['last_step'] = $stepNo;
		$operation['in_progress_step'] = null;
		$operation['last_response'] = $this->responseFromOperation($operation, $stepNo + 1);
		if ($operation['status'] !== 'active')
		{
			$operation = $this->compactOperation($operation);
		}
		$operations[$key] = $operation;
		$this->saveOperations($operations);

		return (new Result())->setData($operation['last_response']);
	}

	public function cancel(int $userId, string $gridId, string $token): Result
	{
		return $this->withLock(
			$userId, $gridId, fn(): Result => $this->terminate($userId, $gridId, $token, 'stopped'),
		);
	}

	public function deny(int $userId, string $gridId, string $token): Result
	{
		return $this->withLock(
			$userId, $gridId, fn(): Result => $this->terminate($userId, $gridId, $token, 'denied'),
		);
	}

	public function finalize(int $userId, string $gridId, string $token): Result
	{
		return $this->withLock($userId, $gridId, fn(): Result => $this->finalizeUnlocked($userId, $gridId, $token));
	}

	private function finalizeUnlocked(int $userId, string $gridId, string $token): Result
	{
		if (!$this->validIdentity($userId, $gridId, $token))
		{
			return $this->error('Invalid VAT batch request.', 'INVALID_REQUEST');
		}

		$operations = $this->getOperations();
		$key = $this->key($userId, $gridId, $token);
		if (isset($operations[$key]))
		{
			$operation = $operations[$key];
			if ($operation['status'] === 'active')
			{
				return $this->error('VAT batch operation is still active.', 'CONFLICT');
			}

			$operations[$key] = $this->compactOperation($operation);
			$this->saveOperations($operations);
		}

		return (new Result())->setData(['finalized' => true]);
	}

	private function terminate(int $userId, string $gridId, string $token, string $status): Result
	{
		if (!$this->validIdentity($userId, $gridId, $token))
		{
			return $this->error('Invalid VAT batch request.', 'INVALID_REQUEST');
		}

		$operations = $this->getOperations();
		$key = $this->key($userId, $gridId, $token);
		if (!isset($operations[$key]))
		{
			return $this->error('VAT batch operation has expired.', 'NOT_FOUND');
		}

		$operation = $operations[$key];
		if ($operation['status'] === 'active' || ($status === 'denied' && $operation['status'] !== 'denied'))
		{
			$operation['status'] = $status;
			if (isset($operation['processed']))
			{
				$operation['last_response'] = $this->responseFromOperation($operation, ($operation['last_step'] ?? 0) + 1);
			}
			$operation = $this->compactOperation($operation);
			$operations[$key] = $operation;
			$this->saveOperations($operations);
		}

		return $operation['status'] === 'denied'
			? $this->error('Access denied.', 'ACCESS_DENIED')
			: (new Result())->setData($operation['last_response']);
	}

	private function compactOperation(array $operation): array
	{
		return [
			'user_id' => $operation['user_id'],
			'payload_hash' => $operation['payload_hash'],
			'prepare_response' => $operation['prepare_response'],
			'last_response' => $operation['last_response'],
			'status' => $operation['status'],
			'expires_at' => $operation['expires_at'],
		];
	}

	private function responseFromOperation(array $operation, int $nextStepNo): array
	{
		return $this->response(
			$operation['processed'],
			$operation['total'],
			$operation['successful'],
			$operation['failed'],
			$operation['errors'],
			$operation['status'],
			$nextStepNo,
		);
	}

	private function response(
		int $processed,
		int $total,
		int $successful,
		int $failed,
		array $errors,
		string $status,
		int $nextStepNo,
	): array
	{
		$culture = Application::getInstance()->getContext()->getCulture();
		$formatCount = static fn(int $count): string => number_format(
			$count,
			0,
			$culture->getNumberDecimalSeparator(),
			$culture->getNumberThousandsSeparator(),
		);
		$completed = $status !== 'active';
		if (!$completed)
		{
			$summary = Loc::getMessage('CRM_VAT_GRID_BATCH_PROGRESS', [
				'#PROCESSED#' => $formatCount($processed),
				'#TOTAL#' => $formatCount($total),
			]) ?: "{$processed} of {$total}";
		}
		else
		{
			$key = $status === 'stopped' ? 'CRM_VAT_GRID_BATCH_STOPPED' : 'CRM_VAT_GRID_BATCH_COMPLETED';
			$summary = Loc::getMessage($key, [
				'#SUCCESSFUL#' => $formatCount($successful),
				'#FAILED#' => $formatCount($failed),
			]) ?: "{$successful} succeeded, {$failed} failed";
		}
		$response = [
			'STATUS' => $completed ? 'COMPLETED' : 'PROGRESS',
			'PROCESSED_ITEMS' => $processed,
			'TOTAL_ITEMS' => $total,
			'SUCCESSFUL_ITEMS' => $successful,
			'FAILED_ITEMS' => $failed,
			'FORMATTED_SUCCESSFUL_ITEMS' => $formatCount($successful),
			'FORMATTED_FAILED_ITEMS' => $formatCount($failed),
			'ITEM_ERRORS' => $errors,
			'SUMMARY' => $summary,
			'nextStepNo' => $nextStepNo,
		];
		if ($completed)
		{
			$response['FINALIZE'] = true;
		}
		else
		{
			$response['NEXT_ACTION'] = 'process';
		}

		return $response;
	}

	private function normalizePayload(string $kind, string $scope, array $ids, array $fields): ?array
	{
		if (!in_array($kind, ['edit', 'delete'], true) || !in_array($scope, ['selected', 'all'], true))
		{
			return null;
		}
		if ($scope === 'all')
		{
			return $kind === 'delete' && $ids === [] && $fields === []
				? ['kind' => $kind, 'scope' => $scope, 'ids' => [], 'fields' => []]
				: null;
		}
		if (count($ids) === 0 || count($ids) > self::MAX_SELECTED_IDS)
		{
			return null;
		}

		$normalizedIds = [];
		foreach ($ids as $id)
		{
			$parsedId = $this->positiveId($id);
			if ($parsedId === null)
			{
				return null;
			}
			$normalizedIds[$parsedId] = $parsedId;
		}
		sort($normalizedIds, SORT_NUMERIC);
		if ($kind === 'delete')
		{
			return $fields === []
				? ['kind' => $kind, 'scope' => $scope, 'ids' => $normalizedIds, 'fields' => []]
				: null;
		}

		$normalizedFields = [];
		if (strlen(serialize($fields)) > 65536)
		{
			return null;
		}
		foreach ($fields as $id => $rowFields)
		{
			$parsedId = $this->positiveId($id);
			if ($parsedId === null || !in_array($parsedId, $normalizedIds, true) || !is_array($rowFields))
			{
				return null;
			}
			if ($rowFields === [] || count($rowFields) > 4)
			{
				return null;
			}
			if (array_key_exists('C_SORT', $rowFields) && array_key_exists('SORT', $rowFields))
			{
				return null;
			}
			$normalizedRow = [];
			foreach ($rowFields as $field => $value)
			{
				if (!in_array($field, ['NAME', 'RATE', 'ACTIVE', 'SORT', 'C_SORT'], true))
				{
					return null;
				}
				$field = $field === 'C_SORT' ? 'SORT' : $field;
				$value = $this->normalizeField($field, $value);
				if ($value === null)
				{
					return null;
				}
				$normalizedRow[$field] = $value;
			}
			ksort($normalizedRow);
			$normalizedFields[$parsedId] = $normalizedRow;
		}
		if (count($normalizedFields) !== count($normalizedIds))
		{
			return null;
		}
		ksort($normalizedFields, SORT_NUMERIC);

		return [
			'kind' => $kind,
			'scope' => $scope,
			'ids' => $normalizedIds,
			'fields' => $normalizedFields,
		];
	}

	private function normalizeField(string $field, mixed $value): string|int|float|null
	{
		if ($field === 'NAME')
		{
			if (!is_string($value))
			{
				return null;
			}
			$name = trim($value);

			return $name !== '' && mb_strlen($name) <= 50 ? $name : null;
		}
		if ($field === 'ACTIVE')
		{
			return in_array($value, ['Y', 'N'], true) ? $value : null;
		}
		if ($field === 'RATE')
		{
			$value = is_string($value) ? trim($value) : $value;
			if (!is_int($value) && !is_float($value) && !is_string($value))
			{
				return null;
			}
			if (!is_numeric($value))
			{
				return null;
			}
			$rate = (float)$value;

			return is_finite($rate) && $rate >= 0 ? $rate : null;
		}
		if ($field === 'SORT')
		{
			if (is_int($value))
			{
				return $value >= -2147483648 && $value <= 2147483647 ? $value : null;
			}
			if (!is_string($value))
			{
				return null;
			}
			$value = trim($value);
			if (preg_match('/^[+-]?[0-9]+$/D', $value) !== 1)
			{
				return null;
			}
			$negative = $value[0] === '-';
			$digits = ltrim(ltrim($value, '+-'), '0');
			if ($digits === '')
			{
				return 0;
			}
			$max = $negative ? '2147483648' : '2147483647';
			if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0))
			{
				return null;
			}

			return (int)($negative ? '-' . $digits : $digits);
		}

		return null;
	}

	private function positiveId(mixed $id): ?int
	{
		if (is_int($id))
		{
			return $id > 0 ? $id : null;
		}
		if (!is_string($id) || preg_match('/^[0-9]+$/D', $id) !== 1)
		{
			return null;
		}
		$digits = ltrim($id, '0');
		$max = (string)PHP_INT_MAX;
		if (
			$digits === ''
			|| strlen($digits) > strlen($max)
			|| (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)
		)
		{
			return null;
		}

		return (int)$digits;
	}

	private function validIdentity(int $userId, string $gridId, string $token): bool
	{
		if ($this->session->isAccessible() && !$this->session->isStarted())
		{
			$this->session->start();
		}

		return $userId > 0
			&& $gridId === self::GRID_ID
			&& strlen($token) <= self::MAX_TOKEN_LENGTH
			&& preg_match('/^[A-Za-z0-9_-]+$/D', $token) === 1
			&& $this->session->isAccessible()
			&& $this->session->isStarted();
	}

	private function key(int $userId, string $gridId, string $token): string
	{
		return hash('sha256', $userId . ':' . $gridId . ':' . $token);
	}

	private function getOperations(): array
	{
		$operations = $this->session->get(self::SESSION_KEY);
		$operations = is_array($operations) ? $operations : [];
		$now = time();
		foreach ($operations as $key => $operation)
		{
			if (!is_array($operation) || ($operation['expires_at'] ?? 0) <= $now)
			{
				unset($operations[$key]);
			}
		}
		$this->saveOperations($operations);

		return $operations;
	}

	private function saveOperations(array $operations): void
	{
		$this->session->set(self::SESSION_KEY, $operations);
	}

	private function activeCount(array $operations, int $userId): int
	{
		$count = 0;
		foreach ($operations as $operation)
		{
			if ($operation['user_id'] === $userId && $operation['status'] === 'active')
			{
				$count++;
			}
		}

		return $count;
	}

	private function error(string $message, string $code): Result
	{
		$key = match ($code)
		{
			'ACCESS_DENIED' => 'CRM_VAT_GRID_BATCH_ACCESS_DENIED',
			'BUSY' => 'CRM_VAT_GRID_BATCH_BUSY',
			'NOT_FOUND' => 'CRM_VAT_GRID_BATCH_NOT_FOUND',
			'STEP_UNCERTAIN' => 'CRM_VAT_GRID_BATCH_STEP_UNCERTAIN',
			'ROW_ERROR' => 'CRM_VAT_GRID_BATCH_ROW_ERROR',
			default => 'CRM_VAT_GRID_BATCH_ERROR',
		};

		return (new Result())->addError(new Error(Loc::getMessage($key) ?: $message, $code));
	}

	private function payloadHash(array $payload): string
	{
		return hash('sha256', serialize($payload));
	}

	private function withLock(int $userId, string $gridId, callable $action): Result
	{
		$lockName = 'crm_vat_batch_' . substr(hash('sha256', $userId . ':' . $gridId), 0, 40);
		if (!$this->acquireOperationLock($lockName))
		{
			return $this->error('VAT batch operation is busy.', 'BUSY');
		}

		try
		{
			return $action();
		}
		finally
		{
			try
			{
				if ($this->session->isStarted())
				{
					$this->session->save();
				}
			}
			finally
			{
				$this->releaseOperationLock($lockName);
			}
		}
	}

	protected function acquireOperationLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, 0);
	}

	protected function releaseOperationLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}
}
