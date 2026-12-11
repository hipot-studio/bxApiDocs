<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\IBlock;

use Bitrix\Iblock\PropertyTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

final class ProductPropertyWriter
{
	private const FIELDS = ['NAME', 'SORT', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'XML_ID'];
	private const FLAGS = ['ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE'];

	public function delete(int $id, int $iblockId): Result
	{
		Loader::requireModule('iblock');
		if ($id <= 0 || $iblockId <= 0)
		{
			return $this->error('Invalid property or catalog ID.', 'INVALID_ARGUMENT');
		}
		if (!$this->isCurrentCatalog($iblockId))
		{
			return $this->error('Product catalog has changed.', 'CATALOG_CHANGED');
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if ($this->getProperty($id, $iblockId) === null)
			{
				$this->rollback($connection);

				return $this->error('Property was not found in the catalog.', 'NOT_FOUND');
			}
			if (!\CIBlockProperty::Delete($id))
			{
				$this->rollback($connection);

				return $this->error('Could not delete property.', 'DELETE_FAILED');
			}
			$connection->commitTransaction();

			return new Result();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);
			throw $exception;
		}
	}

	public function update(int $id, int $iblockId, array $fields): Result
	{
		Loader::requireModule('iblock');
		if ($id <= 0 || $iblockId <= 0)
		{
			return $this->error('Invalid property or catalog ID.', 'INVALID_ARGUMENT');
		}
		if (!$this->isCurrentCatalog($iblockId))
		{
			return $this->error('Product catalog has changed.', 'CATALOG_CHANGED');
		}
		$validation = $this->validateFields($fields);
		if (!$validation->isSuccess())
		{
			return $validation;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$property = $this->getProperty($id, $iblockId);
			if ($property === null)
			{
				$this->rollback($connection);

				return $this->error('Property was not found in the catalog.', 'NOT_FOUND');
			}
			if (
				$property['PROPERTY_TYPE'] === 'S'
				&& $property['USER_TYPE'] === 'map_yandex'
				&& ($fields['MULTIPLE'] ?? null) === 'Y'
			)
			{
				$this->rollback($connection);

				return $this->error('Map property cannot be multiple.', 'INVALID_MULTIPLE');
			}

			$legacy = new \CIBlockProperty();
			$fields['IBLOCK_ID'] = $iblockId;
			$fields['PROPERTY_TYPE'] = $property['PROPERTY_TYPE'];
			if (!$legacy->Update($id, $fields))
			{
				$this->rollback($connection);

				return $this->error($legacy->LAST_ERROR ?: 'Could not update property.', 'UPDATE_FAILED');
			}
			$connection->commitTransaction();

			return new Result();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);
			throw $exception;
		}
	}

	private function getProperty(int $id, int $iblockId): ?array
	{
		return PropertyTable::getRow([
			'select' => ['ID', 'PROPERTY_TYPE', 'USER_TYPE'],
			'filter' => ['=ID' => $id, '=IBLOCK_ID' => $iblockId],
		]);
	}

	public function isCurrentCatalog(int $iblockId): bool
	{
		Loader::requireModule('iblock');
		Loader::requireModule('catalog');

		return $iblockId > 0 && $iblockId === (int)\CCrmCatalog::GetDefaultID();
	}

	private function validateFields(array $fields): Result
	{
		if ($fields === [])
		{
			return $this->error('No property fields were supplied.', 'INVALID_ARGUMENT');
		}
		foreach ($fields as $field => $value)
		{
			if (!is_string($field) || !in_array($field, self::FIELDS, true))
			{
				return $this->error('Property field is not editable.', 'INVALID_FIELD');
			}
			if (in_array($field, self::FLAGS, true) && !in_array($value, ['Y', 'N'], true))
			{
				return $this->error('Property flag must be Y or N.', 'INVALID_VALUE');
			}
			if ($field === 'NAME' && (
				!is_string($value) || trim($value) === '' || mb_strlen($value) > 255
			))
			{
				return $this->error('Property name is required.', 'INVALID_VALUE');
			}
			if ($field === 'XML_ID' && (!is_string($value) || mb_strlen($value) > 100))
			{
				return $this->error('Property XML ID must be a string.', 'INVALID_VALUE');
			}
			if ($field === 'SORT' && !(
				is_int($value) && $value >= 0
				|| is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1
			))
			{
				return $this->error('Property sort must be a non-negative integer.', 'INVALID_VALUE');
			}
		}

		return new Result();
	}

	private function error(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}

	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
			{
				throw $exception;
			}
		}
	}
}
