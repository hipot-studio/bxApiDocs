<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\Controller\ExternalSource\Dataset;
use Bitrix\BIConnector\Controller\ExternalSource\DatasetViewer;
use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDataset;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\Source;
use Bitrix\BIConnector\ExternalSource\Source\ConnectionFailureException;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class RemoteDatasetPreview
{
	/**
	 * @param bool $readErrorsThrown a failed read of the rows is refused instead of an empty preview;
	 *     the read exception goes to the caller, which logs only safe diagnostics, because its message
	 *     may carry the source response with the table contents
	 * @throws \Exception a failed read when $readErrorsThrown is set
	 */
	public function view(
		int $actorId, string $type, array $uiFields, ?int $sourceId, bool $readErrorsThrown = false,
	): Result
	{
		$result = $this->checkReadSourceAccess(
			$actorId, (int)($uiFields['datasetProperties']['id'] ?? 0), $sourceId, $uiFields,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$prepared = (new DatasetFieldsPreparation())->prepare($uiFields, []);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}
		$data = $prepared->getData();
		$dataset = $data['dataset'];
		$datasetId = (int)($dataset['ID'] ?? 0);
		$checker = new TableAccessChecker($actorId);
		if ($datasetId > 0 && $checker->checksTables())
		{
			$stored = ExternalDatasetTable::getRow(['select' => ['NAME'], 'filter' => ['=ID' => $datasetId]]);
			if ($stored !== null && !$checker->canDo(ActionDictionary::ACTION_BIC_TABLE_VIEW, (string)$stored['NAME']))
			{
				return (new Result())->addError(new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_ACCESS_ERROR') ?? '',
					'TABLE_ACCESS_DENIED',
				));
			}
		}
		$createSource = $this->createSource(...);
		if ($readErrorsThrown)
		{
			$createSource = static function (Type $type, int $sourceId) use ($createSource): Source\Base {
				return $createSource($type, $sourceId)->throwReadErrors();
			};
		}
		$viewer = new DatasetViewer(Type::from($type), $data['fields'], $data['settings'], $createSource);
		if ($sourceId)
		{
			$viewer->setSourceId($sourceId)->setExternalTableData($dataset);
		}
		try
		{
			return (new Result())->setData($viewer->getDataForView());
		}
		catch (\Exception $e)
		{
			if ($readErrorsThrown && !self::isTableNotFound($e))
			{
				throw $e;
			}

			return (new Result())->addError(self::viewError($e, false));
		}
	}

	private static function isTableNotFound(\Exception $e): bool
	{
		return $e instanceof ArgumentException && $e->getParameter() === 'entityName';
	}

	public function checkReadSourceAccess(int $actorId, int $datasetId, ?int $sourceId, array $fields): Result
	{
		$dataset = $datasetId > 0 ? ExternalDatasetTable::getById($datasetId)->fetchObject() : null;
		$sourceId = (int)$sourceId ?: (int)($fields['connectionSettings']['connectionId'] ?? 0);
		$sourceId = $sourceId ?: (int)$dataset?->getSourceId();
		if ($sourceId <= 0 || ($dataset && self::isStoredTableOf($dataset, $sourceId, $fields)))
		{
			return new Result();
		}
		$error = SourceAccessGuard::checkUse($sourceId, $actorId);

		return $error ? (new Result())->addError($error) : new Result();
	}

	private static function isStoredTableOf(ExternalDataset $dataset, int $sourceId, array $fields): bool
	{
		if ((int)$dataset->getSourceId() !== $sourceId)
		{
			return false;
		}
		$properties = $fields['datasetProperties'] ?? [];
		$stored = ['externalCode' => (string)$dataset->getExternalCode(),
			'externalName' => (string)$dataset->getExternalName()];
		foreach ($stored as $code => $value)
		{
			if (isset($properties[$code]) && (string)$properties[$code] !== $value)
			{
				return false;
			}
		}

		return true;
	}

	public static function viewError(\Exception $e, bool $restDiagnostics): UserFacingError
	{
		if (self::isTableNotFound($e))
		{
			return new UserFacingError($e->getMessage(), Dataset::ERROR_SOURCE_TABLE_NOT_FOUND);
		}
		if ($e instanceof ConnectionFailureException && $restDiagnostics)
		{
			return new UserFacingError($e->getMessage(), $e->getFailure()->value, [
				'address' => $e->getAddress(),
				'status' => $e->getStatus(),
			]);
		}
		Logger::logErrors([new Error($e->getMessage())], ['EXCEPTION_CODE' => $e->getCode()]);

		return new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_VIEW_ERROR'));
	}

	protected function createSource(Type $type, int $sourceId): Source\Base
	{
		return Source\Factory::getSource($type, $sourceId);
	}
}
