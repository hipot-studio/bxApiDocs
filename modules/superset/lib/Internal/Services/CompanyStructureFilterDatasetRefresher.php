<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
use Bitrix\Superset\Internal\Api\Dataset;
use Bitrix\Superset\Internal\Connector\SupersetInstance;
use Bitrix\Superset\Internal\Entities\Server;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\RequestResult;
use Bitrix\Superset\Internal\Support\InstanceUnavailableStatus;

final class CompanyStructureFilterDatasetRefresher
{
	public const STATUS_UPDATED = 'updated';
	public const STATUS_UNCHANGED = 'unchanged';
	public const STATUS_MISSING = 'missing';

	private const TERMINAL_HTTP_STATUSES = [
		HttpStatus::DEACTIVATED_INSTANCE,
		HttpStatus::SERVER_DOWN,
	];

	private Dataset $datasetApi;

	public function __construct(Server $server, ?SupersetInstance $connector = null)
	{
		$this->datasetApi = new Dataset($connector ?? new SupersetInstance($server));
	}

	public function run(): Result
	{
		$result = new Result();
		$statuses = [];

		foreach (FilterDatasetCatalog::COMPANY_STRUCTURE_FILTER_DATASETS as $tableName)
		{
			$refreshResult = $this->refreshDataset($tableName);
			if ($refreshResult->isSuccess())
			{
				$statuses[$tableName] = $refreshResult->getData()['status'];

				continue;
			}

			$result->addErrors($refreshResult->getErrors());
			if (in_array($refreshResult->getData()['httpStatus'] ?? null, self::TERMINAL_HTTP_STATUSES, true))
			{
				break;
			}
		}

		$result->setData(['datasets' => $statuses]);

		return $result;
	}

	private function refreshDataset(string $tableName): Result
	{
		$lookupResult = $this->datasetApi->getDatasetsList([
			['col' => 'table_name', 'opr' => 'eq', 'value' => $tableName],
			['col' => 'schema', 'opr' => 'eq', 'value' => (string)FilterDatasetCatalog::getSchema($tableName)],
		]);
		if (!$lookupResult->isSuccess() || $lookupResult->getHttpStatus() !== HttpStatus::OK)
		{
			return self::createRequestError("Failed to get dataset '{$tableName}'", $lookupResult);
		}

		$answer = self::decodeAnswer($lookupResult->getAnswer());
		$count = $answer['count'] ?? null;
		if (!is_int($count) || $count < 0)
		{
			return self::createInvalidAnswerError($tableName, $lookupResult);
		}

		if ($count === 0)
		{
			return self::createStatusResult(self::STATUS_MISSING);
		}

		if ($count > 1)
		{
			return self::createErrorResult("Ambiguous dataset '{$tableName}': {$count} datasets found", $lookupResult);
		}

		$dataset = $answer['result'][0] ?? null;
		$id = is_array($dataset) ? ($dataset['id'] ?? null) : null;
		$currentSql = is_array($dataset) ? ($dataset['sql'] ?? null) : null;
		if (!is_int($id) || $id <= 0 || !is_string($currentSql))
		{
			return self::createInvalidAnswerError($tableName, $lookupResult);
		}

		$sql = (string)FilterDatasetCatalog::getSql($tableName);
		if ($currentSql === $sql)
		{
			return self::createStatusResult(self::STATUS_UNCHANGED);
		}

		$updateResult = $this->datasetApi->updateDataset($id, ['sql' => $sql], false);
		if (!$updateResult->isSuccess() || $updateResult->getHttpStatus() !== HttpStatus::OK)
		{
			return self::createRequestError("Failed to update dataset '{$tableName}'", $updateResult);
		}

		return self::createStatusResult(self::STATUS_UPDATED);
	}

	private static function decodeAnswer(string $answer): ?array
	{
		try
		{
			$decoded = Json::decode($answer);
		}
		catch (ArgumentException)
		{
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	private static function createStatusResult(string $status): Result
	{
		return (new Result())->setData(['status' => $status]);
	}

	private static function createRequestError(string $message, RequestResult $requestResult): Result
	{
		$message .= "; Answer: {$requestResult->getAnswer()}";
		$message .= "; Http status: {$requestResult->getHttpStatus()}";
		$message .= '; Errors: ' . implode(', ', $requestResult->getErrorMessages());

		return self::createErrorResult($message, $requestResult);
	}

	private static function createInvalidAnswerError(string $tableName, RequestResult $requestResult): Result
	{
		return self::createErrorResult("Invalid get dataset response for '{$tableName}'", $requestResult);
	}

	private static function createErrorResult(string $message, RequestResult $requestResult): Result
	{
		return (new Result())
			->addError(InstanceUnavailableStatus::createError($message, $requestResult))
			->setData(['httpStatus' => $requestResult->getHttpStatus()])
		;
	}
}
