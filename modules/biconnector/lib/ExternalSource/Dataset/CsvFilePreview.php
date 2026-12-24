<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\Controller\ExternalSource\DatasetViewer;
use Bitrix\BIConnector\ExternalSource\DatasetManager;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class CsvFilePreview
{
	public function preview(
		array $file, array $dataset, array $fields, array $settings, bool $restDiagnostics = false,
	): Result
	{
		$validated = (new DatasetFileValidator())->validate(Type::Csv, $file);
		if (!$validated->isSuccess())
		{
			return $validated;
		}

		$viewer = new DatasetViewer(Type::Csv, $fields, $settings);
		$viewer->setRestDiagnosticsMode($restDiagnostics);
		$viewer->setFile($file);
		try
		{
			$data = $viewer->getDataForView();
		}
		catch (\Exception $exception)
		{
			return (new Result())->addError(RemoteDatasetPreview::viewError($exception, $restDiagnostics));
		}

		$checked = self::checkAfterView($dataset, $data);
		if (!$checked->isSuccess())
		{
			return $checked;
		}

		return (new Result())->setData(['view' => $data, 'rowCount' => $validated->getData()['rowCount']]);
	}

	public static function checkAfterView(array $dataset, array $data): Result
	{
		$result = new Result();
		if (empty($data['data']))
		{
			return $result->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_CSV_FILE_PREVIEW_EMPTY_DATA'), 'EMPTY_DATA',
			));
		}

		if (!empty($dataset['ID']) && (int)$dataset['ID'] > 0)
		{
			$fields = DatasetManager::getDatasetFieldsById((int)$dataset['ID']);
			if ($fields->count() !== count($data['data'][0]))
			{
				$result->addError(new UserFacingError(
					Loc::getMessage('BICONNECTOR_CSV_FILE_PREVIEW_DIFFERENT_COUNT_FIELDS') ?? '',
					'DIFFERENT_COUNT_FIELDS',
				));
			}
		}

		return $result;
	}
}
