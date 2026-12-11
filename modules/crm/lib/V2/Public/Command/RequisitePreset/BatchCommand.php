<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\RequisitePreset;

use Bitrix\Crm\EntityPreset;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\RequisitePreset\BatchService;
use Bitrix\Crm\V2\Internal\Service\RequisitePreset\PresetService;
use Bitrix\Main;
use Bitrix\Main\DB\TransactionException;

final class BatchCommand
{
	public function __construct(
		private readonly int $userId,
		private readonly string $stage,
		private readonly array $payload,
		private readonly ?BatchService $service = null,
		private readonly ?PresetService $presetService = null,
		private readonly ?EntityPreset $preset = null,
	)
	{
	}

	public function run(): Main\Result
	{
		if ($this->userId <= 0 || $this->userId !== (int)Container::getInstance()->getContext()->getUserId()
			|| !Container::getInstance()->getUserPermissions($this->userId)->isCrmAdmin())
		{
			return (new Main\Result())->addError(new Main\Error('', 'ACCESS_DENIED'));
		}
		return ($this->service ?? new BatchService())->run(
			$this->userId,
			$this->stage,
			$this->payload,
			fn(int $id, array $patch, array $row): ?array => $this->update($id, $patch, $row),
		);
	}

	private function update(int $id, array $patch, array $row): ?array
	{
		$preset = $this->preset ?? EntityPreset::getSingleInstance();
		if ((int)$row['ENTITY_TYPE_ID'] !== EntityPreset::Requisite)
		{
			return ['code' => 'PRESET_NOT_FOUND'];
		}
		$fields = array_replace(
			['NAME' => $row['NAME'], 'ACTIVE' => $row['ACTIVE'], 'SORT' => $row['SORT']],
			$patch,
		);
		$connection = Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			$result = ($this->presetService ?? new PresetService($preset))->save(
				$id,
				$fields,
				currentRow: $row,
				updateFieldNames: array_keys($patch),
			);
			if ($result->isSuccess())
			{
				$connection->commitTransaction();
				return null;
			}
			$this->rollback($connection);
			$error = $result->getErrors()[0];
			$code = (string)$error->getCode();
			if (!in_array($code, ['INVALID_ARGUMENT', 'PRESET_NOT_FOUND'], true))
			{
				return ['code' => 'PRESET_OPERATION_FAILED'];
			}
			$failure = ['code' => $code];
			$field = $error->getCustomData()['field'] ?? null;
			if ($code === 'INVALID_ARGUMENT' && is_string($field))
			{
				$failure['field'] = $field;
			}
			return $failure;
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);
			throw $exception;
		}
	}

	private function rollback(Main\DB\Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}
}
