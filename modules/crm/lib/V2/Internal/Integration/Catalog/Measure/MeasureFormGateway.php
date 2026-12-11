<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Catalog\Measure;

use Bitrix\Catalog\MeasureTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * @internal
 */
class MeasureFormGateway
{
	public function findById(int $id): ?array
	{
		Loader::requireModule('catalog');

		$row = \CCatalogMeasure::getList(
			[],
			['ID' => $id],
			false,
			['nTopCount' => 1],
			['ID', 'CODE', 'MEASURE_TITLE', 'SYMBOL_RUS', 'SYMBOL_INTL', 'SYMBOL_LETTER_INTL', 'IS_DEFAULT'],
		)->Fetch()
		;
		if ($row === false)
		{
			return null;
		}

		return [
			'CODE' => $row['CODE'],
			'MEASURE_TITLE' => $row['MEASURE_TITLE'],
			'SYMBOL_RUS' => $row['SYMBOL_RUS'],
			'SYMBOL_INTL' => $row['SYMBOL_INTL'],
			'SYMBOL_LETTER_INTL' => $row['SYMBOL_LETTER_INTL'],
			'IS_DEFAULT' => $row['IS_DEFAULT'],
		];
	}

	public function findIdByCode(int $code): ?int
	{
		Loader::requireModule('catalog');

		$row = MeasureTable::query()
			->setSelect(['ID'])
			->where('CODE', $code)
			->setLimit(1)
			->fetch()
		;

		return $row === false ? null : (int)$row['ID'];
	}

	public function save(?int $id, array $fields): Result
	{
		Loader::requireModule('catalog');
		$connection = Application::getConnection();
		$connection->startTransaction();

		$savedId = false;
		try
		{
			$catalogFields = [
				'CODE' => $fields['CODE'],
				'MEASURE_TITLE' => $fields['MEASURE_TITLE'],
				'SYMBOL_RUS' => $fields['SYMBOL_RUS'],
				'SYMBOL_INTL' => $fields['SYMBOL_INTL'],
				'SYMBOL_LETTER_INTL' => $fields['SYMBOL_LETTER_INTL'],
				'IS_DEFAULT' => $fields['IS_DEFAULT'],
			];
			$savedId = $id === null
				? \CCatalogMeasure::add($catalogFields)
				: \CCatalogMeasure::update($id, $catalogFields)
			;
		}
		catch (\Throwable)
		{
			$savedId = false;
		}

		if (!is_int($savedId) || $savedId <= 0)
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

			return (new Result())->addError(new Error('', 'SAVE_FAILED'));
		}

		try
		{
			$connection->commitTransaction();
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('', 'SAVE_FAILED'));
		}

		return (new Result())->setData(['id' => $savedId]);
	}
}
