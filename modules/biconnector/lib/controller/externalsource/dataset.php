<?php

namespace Bitrix\BIConnector\Controller\ExternalSource;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\ExternalSource\Dataset\ExternalDatasetCreate;
use Bitrix\BIConnector\ExternalSource\SupersetIntegration;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\ExternalSource\FieldType;
use Bitrix\BIConnector\ExternalSource\Validation\ImportDataValidator;
use Bitrix\BIConnector\ExternalSource\Validation\Rules\RulesProvider;
use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Internal\Feature\FlagGate;
use Bitrix\BIConnector\Superset\ActionFilter\BIConstructorAccess;
use Bitrix\BIConnector\Superset\ActionFilter\ExternalDashboardConfigAccess;
use Bitrix\BIConnector\Superset\ActionFilter\SupersetLoginAccess;
use Bitrix\BIConnector\Superset\Error\IntegrationErrorPresenter;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\IO;
use Bitrix\BIConnector\ExternalSource;
use Bitrix\BIConnector\Integration\UI\FileUploader;
use Bitrix\BIConnector\Integration\Superset\SupersetController;
use Bitrix\BIConnector\Integration\Superset\SupersetInitializer;
use Bitrix\BIConnector\Integration\UI\FileUploaderController\DatasetUploaderController;

class Dataset extends Controller
{
	public const ERROR_SOURCE_TABLE_NOT_FOUND = 'SOURCE_TABLE_NOT_FOUND';

	private const FILE_ROWS_LIMIT = ExternalSource\FileReader\Csv\Settings::MAX_ROWS;
	private const LOG_FILE_SIZE_LIMIT_MB = 10;

	private static array $fileMap = [
		'encoding' => 'encoding',
		'separator' => 'delimiter',
		'firstLineHeader' => 'hasHeaders',
	];

	private ?TableAccessChecker $tableAccessChecker = null;
	private ExternalSource\Dataset\RemoteDatasetPreview $remotePreview;

	public function __construct(?Request $request = null, ?ExternalSource\Dataset\RemoteDatasetPreview $preview = null)
	{
		$this->remotePreview = $preview ?? new ExternalSource\Dataset\RemoteDatasetPreview();
		parent::__construct($request);
	}

	protected function getDefaultPreFilters(): array
	{
		$additionalFilters = [
			new BIConstructorAccess(),
			new ExternalDashboardConfigAccess(
				new LocalizableMessage(
					code: 'BICONNECTOR_CONTROLLER_EXTERNAL_SOURCE_DATASET_ACCESS_ERROR_MSGVER_1',
					phraseSrcFile: __FILE__,
				),
			),
		];

		if (Loader::includeModule('intranet'))
		{
			$additionalFilters[] = new IntranetUser();
		}

		return [
			...parent::getDefaultPreFilters(),
			...$additionalFilters,
		];
	}

	/**
	 * A stored table is read from its own connection by the rights on tables, as before the source axis.
	 * Another connection, or another table of it, is a new import and asks for the use of that connection.
	 * The editor names the connection either as a parameter or inside the fields; a request naming none
	 * reads the stored connection of the table.
	 */
	private function checkReadSourceAccess(int $datasetId, ?int $sourceId, array $fields): bool
	{
		$result = $this->remotePreview->checkReadSourceAccess(
			(int)$this->getCurrentUser()?->getId(), $datasetId, $sourceId, $fields,
		);
		$this->addErrors($result->getErrors());

		return $result->isSuccess();
	}

	public function configureActions(): array
	{
		return [
			'getCreateUrl' => [
				'+prefilters' => [
					new SupersetLoginAccess(),
				],
			],
			'getCreateUrlByName' => [
				'+prefilters' => [
					new SupersetLoginAccess(),
				],
			],
		];
	}

	public function getPrimaryAutoWiredParameter(): ExactParameter
	{
		return new ExactParameter(
			ExternalSource\Internal\ExternalDataset::class,
			'dataset',
			function($className, $id)
			{
				$datasetId = (int)$id;
				if ($datasetId <= 0)
				{
					$this->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_NOT_FOUND_ERROR_MSGVER_1')));

					return null;
				}

				$dataset = ExternalSource\DatasetManager::getById($datasetId);
				if (!$dataset)
				{
					$this->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_NOT_FOUND_ERROR_MSGVER_1')));

					return null;
				}

				return $dataset;
			},
		);
	}

	public function logErrorsIntoFileAction(string $type, array $fields): ?string
	{
		$checkBeforeFileCheckResult = $this->checkAndPrepareBeforeFileCheck($type, $fields);
		if (!$checkBeforeFileCheckResult->isSuccess())
		{
			$this->addErrors($checkBeforeFileCheckResult->getErrors());

			return null;
		}

		$checkBeforeViewData = $checkBeforeFileCheckResult->getData();
		$file = $checkBeforeViewData['file'];

		if (!$file)
		{
			$errorMessage = Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_FILE_NOT_FOUND');
			$this->addError(new UserFacingError($errorMessage));

			return null;
		}

		$datasetFields = $checkBeforeViewData['fields'];
		$datasetSettings = $checkBeforeViewData['settings'];
		$datasetSettings = array_column($datasetSettings, 'FORMAT', 'TYPE');

		$reader = ExternalSource\FileReader\Factory::getReader(Type::Csv, $file);
		$rulesMap = RulesProvider::getRules(Type::Csv, $datasetSettings);
		$validator = new ImportDataValidator($rulesMap, $datasetFields, false);
		$rowsCount = 0;

		$filePath = \CTempFile::GetFileName('errors.html');
		$logFile = new IO\File($filePath);

		global $APPLICATION;
		ob_start();

		$APPLICATION->IncludeComponent('bitrix:biconnector.dataset.import.errors', '', ['part' => 'header', 'datasetTitle' => $fields['datasetProperties']['name'] ?? '']);

		$logFile->putContents(ob_get_clean());

		ob_start();

		$APPLICATION->IncludeComponent('bitrix:biconnector.dataset.import.errors', '', ['part' => 'row']);

		$rowTemplate = ob_get_clean();

		$batchCount = 0;
		$batchContent = '';
		$errorsCount = 0;

		foreach ($reader->readAllRowsByOne() as $fileRowNumber => $row)
		{
			$rowsCount++;
			if ($rowsCount > self::FILE_ROWS_LIMIT)
			{
				$this->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_MAX_ROWS') ?? '',
					),
				);

				return null;
			}

			$rowValidationResult = $validator->validateRow($row);
			if (!$rowValidationResult->isSuccess())
			{
				foreach ($rowValidationResult->getErrors() as $error)
				{
					$errorsCount++;
					$batchCount++;
					$customData = $error->getCustomData();
					$fieldName = '';
					$fieldKey = is_array($customData) ? ($customData['field'] ?? null) : null;
					if ($fieldKey !== null && isset($datasetFields[$fieldKey]))
					{
						$fieldName = $datasetFields[$fieldKey]['NAME'];
					}
					$rowContent = str_replace(
						['#ERROR_NUMBER#', '#MESSAGE#', '#ROW_NUMBER#', '#FIELD_NAME#'],
						[(string)$errorsCount, htmlspecialcharsbx($error->getMessage()), (string)$fileRowNumber, htmlspecialcharsbx($fieldName)],
						$rowTemplate,
					);
					$batchContent .= $rowContent . PHP_EOL;

					if ($batchCount > 1000)
					{
						$logFile->putContents($batchContent, IO\File::APPEND);
						$batchCount = 0;
						$batchContent = '';

						// The log grows only on flush, so the size limit is checked here rather than per row.
						if (($logFile->getSize() / 1024 / 1024) > self::LOG_FILE_SIZE_LIMIT_MB)
						{
							ob_start();

							$APPLICATION->IncludeComponent('bitrix:biconnector.dataset.import.errors', '', ['part' => 'footer_overflow']);

							$logFile->putContents(ob_get_clean(), IO\File::APPEND);

							return $logFile->getContents();
						}
					}
				}
			}
		}

		if (!empty($batchContent))
		{
			$logFile->putContents($batchContent, IO\File::APPEND);
		}

		ob_start();

		$APPLICATION->IncludeComponent('bitrix:biconnector.dataset.import.errors', '', ['part' => 'footer']);

		$logFile->putContents(ob_get_clean(), IO\File::APPEND);

		return $logFile->getContents();
	}

	private function addDatasetSaveErrors(array $errors, string $fallbackMessageCode, string $fallbackCode): void
	{
		$this->addErrors(
			ExternalDatasetCreate::saveErrors($errors, Loc::getMessage($fallbackMessageCode) ?? '', $fallbackCode),
		);
	}

	/**
	 * Adds new external dataset
	 *
	 * @param string $type
	 * @param array $fields
	 * @param int|null $sourceId
	 * @param array $tableGroupIds Groups the new table is bound to; at least one is required.
	 * @return array|null
	 */
	public function addAction(string $type, array $fields, ?int $sourceId = null, array $tableGroupIds = []): ?array
	{
		$isRemote = in_array(Type::tryFrom($type), [Type::Source1C, Type::Mysql, Type::Pgsql, Type::Clickhouse], true)
			&& !($fields['fileProperties'] ?? []);
		$result = (new ExternalDatasetCreate())->create(
			(int)$this->getCurrentUser()?->getId(), $type, $fields, $sourceId, $tableGroupIds,
			prepareFields: $isRemote ? null : fn(array $fields): Result => $this->prepareFields($fields),
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}
		$data = $result->getData();

		return ['id' => $data['id'], 'name' => $data['dataset']['NAME']];
	}

	private function getTableAccessChecker(): TableAccessChecker
	{
		$this->tableAccessChecker ??= new TableAccessChecker();

		return $this->tableAccessChecker;
	}

	/**
	 * Adds the TABLE_ACCESS_DENIED error when the action is allowed in none of the groups of the table.
	 *
	 * @param string $action One of the table actions of ActionDictionary.
	 * @param string $tableCode
	 * @return bool
	 */
	private function checkTableAccess(string $action, string $tableCode): bool
	{
		if ($this->getTableAccessChecker()->canDo($action, $tableCode))
		{
			return true;
		}

		$this->addTableAccessDeniedError();

		return false;
	}

	private function addTableAccessDeniedError(): void
	{
		$this->addError(
			new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_ACCESS_ERROR') ?? '',
				'TABLE_ACCESS_DENIED',
			)
		);
	}

	/**
	 * Updates external dataset
	 *
	 * @param int $id
	 * @param string $type
	 * @param array $fields
	 * @param int|null $sourceId
	 * @return array|null
	 */
	public function updateAction(int $id, string $type, array $fields, ?int $sourceId = null): ?array
	{
		if (!$this->checkReadSourceAccess($id, $sourceId, $fields))
		{
			return null;
		}

		if ($this->getTableAccessChecker()->checksTables())
		{
			$existingDataset = ExternalSource\DatasetManager::getById($id);
			if (!$existingDataset)
			{
				$this->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_NOT_FOUND_ERROR_MSGVER_1') ?? '',
						'NOT_FOUND',
					)
				);

				return null;
			}

			if (!$this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_EDIT, (string)$existingDataset->getName()))
			{
				return null;
			}
		}

		$checkBeforeUpdateResult = $this->checkAndPrepareBeforeUpdate($type, $fields, $sourceId);
		if (!$checkBeforeUpdateResult->isSuccess())
		{
			$this->addErrors($checkBeforeUpdateResult->getErrors());

			return null;
		}

		$checkBeforeAddData = $checkBeforeUpdateResult->getData();
		$dataset = $checkBeforeAddData['dataset'];
		$datasetFields = $checkBeforeAddData['fields'];
		$datasetSettings = $checkBeforeAddData['settings'];

		$updateResult = ExternalSource\DatasetManager::update($id, $dataset, $datasetFields, $datasetSettings);
		if (!$updateResult->isSuccess())
		{
			$this->addDatasetSaveErrors($updateResult->getErrors(), 'BICONNECTOR_EXTERNAL_SOURCE_DATASET_UPDATE_ERROR_MSGVER_1', 'UPDATE_ERROR');

			return null;
		}

		$file = $checkBeforeAddData['file'];
		if ($file)
		{
			try
			{
				$importer = new FileImporter($id, $file);
				$importResult = $importer->reImport();
				if (!$importResult->isSuccess())
				{
					$this->addError(
						new UserFacingError(
							Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_IMPORT_ERROR') ?? '',
							'IMPORT_ERROR',
						),
					);

					return null;
				}
			}
			catch (\Exception)
			{
				$this->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_IMPORT_ERROR') ?? '',
						'IMPORT_ERROR_EXCEPTION',
					),
				);

				return null;
			}

			ExternalDatasetCreate::saveFileParsingSettings($id, $type, $file);
		}

		return [
			'id' => $id,
			'name' => $dataset['NAME'],
		];
	}

	private function checkAndPrepareBeforeUpdate(string $type, array $fields, ?int $sourceId = null): Result
	{
		$result = new Result();

		$enumType = ExternalSource\Type::tryFrom($type);
		if (!$enumType)
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_UNKNOWN_DATASET_TYPE_MSGVER_1'), 'UNKNOWN_TYPE'));

			return $result;
		}

		$prepareResult = $this->prepareFields($fields);
		if (!$prepareResult->isSuccess())
		{
			$result->addErrors($prepareResult->getErrors());

			return $result;
		}

		$preparedFields = $prepareResult->getData();

		$file = $preparedFields['file'];
		$dataset = $preparedFields['dataset'];
		$datasetFields = $preparedFields['fields'];
		$datasetSettings = $preparedFields['settings'];

		if ($file)
		{
			$checkFileResult = $this->checkFile($enumType, $file);
			if (!$checkFileResult->isSuccess())
			{
				$result->addErrors($checkFileResult->getErrors());

				return $result;
			}
		}

		$dataset['DATE_UPDATE'] = new DateTime();
		$dataset['UPDATED_BY_ID'] = $this->getCurrentUser()?->getId();

		$isNeedView = !empty($file) || ($sourceId && !empty($dataset['NAME']));
		if ($isNeedView)
		{
			$viewer = new DatasetViewer($enumType, $datasetFields, $datasetSettings);
			if ($file)
			{
				$viewer->setFile($file);
			}
			elseif ($sourceId)
			{
				$viewer
					->setSourceId($sourceId)
					->setExternalTableData($dataset ?? null)
				;
			}

			$data = $viewer->getData();

			$checkAfterViewResult = $this->checkAfterView($preparedFields, $data, $type);
			if (!$checkAfterViewResult->isSuccess())
			{
				$result->addErrors($checkAfterViewResult->getErrors());

				return $result;
			}
		}

		$result->setData([
			'file' => $file,
			'dataset' => $dataset,
			'fields' => $datasetFields,
			'settings' => $datasetSettings,
		]);

		return $result;
	}

	/**
	 * Views external dataset
	 *
	 * @param string $type
	 * @param array $fields
	 * @param int|null $sourceId
	 * @return ViewResponce|null
	 */
	public function viewAction(string $type, array $fields, ?int $sourceId = null): ?ViewResponce
	{
		if (
			in_array(ExternalSource\Type::tryFrom($type), [Type::Source1C, Type::Mysql, Type::Pgsql, Type::Clickhouse], true)
			&& !($fields['fileProperties'] ?? [])
		)
		{
			$result = $this->remotePreview->view((int)$this->getCurrentUser()?->getId(), $type, $fields, $sourceId);
			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());

				return null;
			}
			$response = new ViewResponce();
			$response->setData($result->getData());

			return $response;
		}

		// a file is read from the upload, so only a connection is checked
		if (
			ExternalSource\Type::tryFrom($type) !== ExternalSource\Type::Csv
			&& !$this->checkReadSourceAccess((int)($fields['datasetProperties']['id'] ?? 0), $sourceId, $fields)
		)
		{
			return null;
		}

		$checkBeforeViewResult = $this->checkAndPrepareBeforeView($type, $fields, $sourceId);
		if (!$checkBeforeViewResult->isSuccess())
		{
			$this->addErrors($checkBeforeViewResult->getErrors());

			return null;
		}

		$checkBeforeViewData = $checkBeforeViewResult->getData();
		$file = $checkBeforeViewData['file'];
		$dataset = $checkBeforeViewData['dataset'];
		$datasetFields = $checkBeforeViewData['fields'];
		$datasetSettings = $checkBeforeViewData['settings'];

		$enumType = ExternalSource\Type::tryFrom($type);
		if (!$enumType)
		{
			return null;
		}

		if (!$file && !$this->canViewPreviewedTable($dataset))
		{
			return null;
		}

		$isRestSourceDiagnosticsEnabled = $this->isRestSourceDiagnosticsEnabled();
		if ($enumType === Type::Csv && $file)
		{
			$preview = (new ExternalSource\Dataset\CsvFilePreview())->preview(
				$file, $dataset, $datasetFields, $datasetSettings, $isRestSourceDiagnosticsEnabled,
			);
			if (!$preview->isSuccess())
			{
				$this->addErrors($preview->getErrors());

				return null;
			}
			$response = new ViewResponce();
			$response->setData($preview->getData()['view']);

			return $response;
		}

		$viewer = new DatasetViewer(
			$enumType,
			$datasetFields,
			$datasetSettings,
		);
		$viewer->setRestDiagnosticsMode($isRestSourceDiagnosticsEnabled);

		if ($file)
		{
			$viewer->setFile($file);
		}
		elseif ($sourceId)
		{
			$viewer
				->setSourceId($sourceId)
				->setExternalTableData($dataset ?? null)
			;
		}

		try
		{
			$data = $viewer->getDataForView();
		}
		catch (\Exception $e)
		{
			$this->addError(ExternalSource\Dataset\RemoteDatasetPreview::viewError($e, $isRestSourceDiagnosticsEnabled));

			return null;
		}

		$checkAfterViewResult = $this->checkAfterView($checkBeforeViewData, $data, $type);
		if (!$checkAfterViewResult->isSuccess())
		{
			$this->addErrors($checkAfterViewResult->getErrors());

			return null;
		}

		$viewResponce = new ViewResponce();
		$viewResponce->setData($data);

		return $viewResponce;
	}

	/**
	 * The preview of a stored table shows its rows, so it asks for the view right the way its slider does.
	 * A table not stored yet has no groups to ask, and a new file is read from the upload.
	 */
	private function canViewPreviewedTable(array $dataset): bool
	{
		$datasetId = (int)($dataset['ID'] ?? 0);
		if ($datasetId <= 0 || !$this->getTableAccessChecker()->checksTables())
		{
			return true;
		}

		$datasetName = self::getDatasetName($datasetId);

		return $datasetName === null || $this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_VIEW, $datasetName);
	}

	private static function getDatasetName(int $datasetId): ?string
	{
		$dataset = ExternalSource\Internal\ExternalDatasetTable::getRow([
			'select' => ['NAME'],
			'filter' => ['=ID' => $datasetId],
		]);

		return $dataset === null ? null : (string)$dataset['NAME'];
	}

	private function isRestSourceDiagnosticsEnabled(): bool
	{
		return (new FlagGate())->isEnabled(
			FlagGate::REST_SOURCE_DIAGNOSTICS,
			(int)$this->getCurrentUser()?->getId(),
		);
	}

	private function checkAndPrepareBeforeView(string $type, array $fields, ?int $sourceId = null): Result
	{
		$result = new Result();

		$enumType = ExternalSource\Type::tryFrom($type);
		if (!$enumType)
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_UNKNOWN_DATASET_TYPE_MSGVER_1'), 'UNKNOWN_TYPE'));

			return $result;
		}

		$prepareResult = $this->prepareFields($fields);
		if (!$prepareResult->isSuccess())
		{
			$result->addErrors($prepareResult->getErrors());

			return $result;
		}

		$preparedFields = $prepareResult->getData();

		$file = $preparedFields['file'];
		$dataset = $preparedFields['dataset'];
		$datasetFields = $preparedFields['fields'];
		$datasetSettings = $preparedFields['settings'];

		if ($file && $enumType !== Type::Csv)
		{
			$checkFileResult = $this->checkFile($enumType, $file);
			if (!$checkFileResult->isSuccess())
			{
				$result->addErrors($checkFileResult->getErrors());

				return $result;
			}
		}

		$result->setData([
			'file' => $file,
			'dataset' => $dataset,
			'fields' => $datasetFields,
			'settings' => $datasetSettings,
		]);

		return $result;
	}

	private function checkAfterView(array $preparedFields, array $viewData, string $type): Result
	{
		return ExternalSource\Type::tryFrom($type) === Type::Csv
			? ExternalSource\Dataset\CsvFilePreview::checkAfterView($preparedFields['dataset'], $viewData)
			: new Result();
	}

	public function checkFileAction(string $type, array $fields, ?int $rowsLimit = null): ?array
	{
		$checkBeforeFileCheckResult = $this->checkAndPrepareBeforeFileCheck($type, $fields);
		if (!$checkBeforeFileCheckResult->isSuccess())
		{
			$this->addErrors($checkBeforeFileCheckResult->getErrors());

			return null;
		}

		$checkBeforeViewData = $checkBeforeFileCheckResult->getData();
		$file = $checkBeforeViewData['file'];

		if (!$file)
		{
			$errorMessage = Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_FILE_NOT_FOUND');
			$this->addError(new UserFacingError($errorMessage));

			return null;
		}

		$datasetFields = $checkBeforeViewData['fields'];
		$datasetSettings = $checkBeforeViewData['settings'];
		$datasetSettings = array_column($datasetSettings, 'FORMAT', 'TYPE');

		$result = (new ExternalSource\Dataset\CsvPreparedFileCheck())->check(
			$file, $datasetFields, $datasetSettings, $rowsLimit,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	private function checkAndPrepareBeforeFileCheck(string $type, array $fields, ?int $sourceId = null): Result
	{
		$result = new Result();

		$enumType = ExternalSource\Type::tryFrom($type);
		if (!$enumType)
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_UNKNOWN_DATASET_TYPE_MSGVER_1'), 'UNKNOWN_TYPE'));

			return $result;
		}

		$prepareResult = $this->prepareFields($fields);
		if (!$prepareResult->isSuccess())
		{
			$result->addErrors($prepareResult->getErrors());

			return $result;
		}

		$preparedFields = $prepareResult->getData();

		$file = $preparedFields['file'];
		$datasetFields = $preparedFields['fields'];
		$datasetSettings = $preparedFields['settings'];

		if ($file)
		{
			$checkFileResult = $this->checkIsFileEmpty($enumType, $file);
			if (!$checkFileResult->isSuccess())
			{
				$result->addErrors($checkFileResult->getErrors());

				return $result;
			}
		}

		$result->setData([
			'file' => $file,
			'fields' => $datasetFields,
			'settings' => $datasetSettings,
		]);

		return $result;
	}

	/**
	 * Deletes external dataset
	 *
	 * @param int $id
	 * @return bool|null
	 */
	public function deleteAction(int $id): ?bool
	{
		if ($this->getTableAccessChecker()->checksTables())
		{
			$dataset = ExternalSource\DatasetManager::getById($id);
			if ($dataset && !$this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_EDIT, (string)$dataset->getName()))
			{
				return null;
			}
		}

		$deleteResult = ExternalSource\DatasetManager::delete($id);
		if (!$deleteResult->isSuccess())
		{
			$userFacingErrors = array_filter(
				$deleteResult->getErrors(),
				static fn(Error $error): bool => $error instanceof UserFacingError,
			);
			if ($userFacingErrors !== [])
			{
				$this->addErrors(array_values($userFacingErrors));

				return null;
			}

			$this->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_DELETE_ERROR_MSGVER_1'), 'DELETE_ERROR'));

			return null;
		}

		return true;
	}

	/**
	 * Get for external datasets related superset datasets
	 *
	 * @param ExternalSource\Internal\ExternalDataset $dataset
	 * @return array|null
	 */
	public function getRelatedSupersetDatasetsAction(ExternalSource\Internal\ExternalDataset $dataset): ?array
	{
		if (!SupersetInitializer::isSupersetReady())
		{
			return null;
		}

		if (!$this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_VIEW, (string)$dataset->getName()))
		{
			return null;
		}

		$supersetIntegration = new SupersetIntegration();
		$supersetDatasetsResult = $supersetIntegration->loadSupersetDatasets($dataset);

		if (!$supersetDatasetsResult->isSuccess())
		{
			$this->addError(IntegrationErrorPresenter::present(
				$supersetDatasetsResult->getErrors(),
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_RELATED_SUPERSET_ERROR'),
			));

			return null;
		}

		return $supersetDatasetsResult->getData();
	}

	public function syncFieldAction(ExternalSource\Internal\ExternalDataset $dataset): ?ViewResponce
	{
		if (!$this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_EDIT, (string)$dataset->getName()))
		{
			return null;
		}

		$sourceId = $dataset->getSourceId();

		$fields = [];
		foreach (ExternalSource\DatasetManager::getDatasetFieldsById($dataset->getId()) as $field)
		{
			$fields[] = [
				'ID' => $field->getId(),
				'TYPE' => $field->getType(),
				'NAME' => $field->getName(),
				'EXTERNAL_CODE' => $field->getExternalCode(),
				'VISIBLE' => $field->getVisible(),
				'DESCRIPTION' => $field->getDescription(),
			];
		}

		$settings = [];
		foreach (ExternalSource\DatasetManager::getDatasetSettingsById($dataset->getId()) as $setting)
		{
			$settings[] = [
				'TYPE' => $setting->getType(),
				'FORMAT' => $setting->getFormat(),
			];
		}

		if ($settings === [] && Type::tryFrom($dataset->getType()) === Type::Rest)
		{
			$settings = [
				[
					'TYPE' => FieldType::Date->value,
					'FORMAT' => \Bitrix\BIConnector\ExternalSource\Const\Date::Ymd_dash->value,
				],
				[
					'TYPE' => FieldType::DateTime->value,
					'FORMAT' => \Bitrix\BIConnector\ExternalSource\Const\DateTime::Ymd_dash_His_colon->value,
				],
				[
					'TYPE' => FieldType::Double->value,
					'FORMAT' => \Bitrix\BIConnector\ExternalSource\Const\DoubleDelimiter::DOT->value,
				],
			];
		}

		$externalTableData = [
			'NAME' => $dataset->getName(),
			'DESCRIPTION' => $dataset->getDescription(),
			'EXTERNAL_CODE' => $dataset->getExternalCode(),
			'EXTERNAL_NAME' => $dataset->getExternalName(),
		];

		$viewer = new DatasetViewer(
			$dataset->getEnumType(),
			$fields,
			$settings,
		);

		$viewer
			->setSourceId($sourceId)
			->setExternalTableData($externalTableData)
		;

		try
		{
			$data = $viewer->getDataForSync();
		}
		catch (\Exception)
		{
			$this->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_SYNC_FIELDS_ERROR')));

			return null;
		}

		$data['isChanged'] = false;
		if (
			count($fields) !== count($data['headers'])
			|| count($fields) !== count(array_column($data['headers'], 'id'))
		)
		{
			$data['isChanged'] = true;
		}

		$viewResponce = new ViewResponce();
		$viewResponce->setData($data);

		return $viewResponce;
	}

	public function exportAction(ExternalSource\Internal\ExternalDataset $dataset, string $exportFormat): ?string
	{
		if (!$this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_EXPORT, (string)$dataset->getName()))
		{
			return null;
		}

		if (!$dataset || $dataset->getEnumType() !== Type::Csv)
		{
			$errorMessage = Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_EXPORT_ERROR_INVALID_DATASET');
			$this->addError(new UserFacingError($errorMessage));

			return null;
		}

		$exportType = ExternalSource\Exporter\ExportType::tryFrom($exportFormat);
		if (!$exportType)
		{
			$errorMessage = Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_EXPORT_ERROR_INVALID_FORMAT');
			$this->addError(new UserFacingError($errorMessage));

			return null;
		}

		$writer = ExternalSource\Exporter\WriterFactory::getWriter($exportType);
		$dataProvider = ExternalSource\Exporter\DataProviderFactory::getDataProvider($dataset);
		$settings = new ExternalSource\Exporter\Settings($dataset, $writer, $dataProvider);
		$exporter = new ExternalSource\Exporter\Exporter($settings);

		$result = $exporter->export();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		/** @var IO\File $file */
		$file = $result->getData()['file'];

		return $file->getContents();
	}

	private function prepareFields(array $fields): Result
	{
		$result = new Result();

		$fileProperties = $fields['fileProperties'] ?? [];

		$resultFile = [];

		if ($fileProperties)
		{
			$fileId = $fileProperties['fileToken'] ?? null;
			if ($fileId)
			{
				$datasetUploaderController = new DatasetUploaderController();
				$uploader = new FileUploader($datasetUploaderController);
				$pendingFiles = $uploader->getUploader()->getPendingFiles([$fileId]);

				$pendingFile = $pendingFiles->get($fileId);
				if ($pendingFile && $pendingFile->isValid())
				{
					try
					{
						$fileId = $pendingFile->getFileId();
						$fileData = $fileId !== null ? \CFile::MakeFileArray($fileId) : null;
						if ($fileData && !empty($fileData['tmp_name']))
						{
							$resultFile['path'] = $fileData['tmp_name'];

							foreach ($fileProperties as $code => $value)
							{
								if (isset(self::$fileMap[$code]))
								{
									if ($code === 'firstLineHeader')
									{
										$value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
									}

									$resultFile[self::$fileMap[$code]] = $value;
								}
							}
						}
					}
					catch (\Exception)
					{
						$result->addError(
							new UserFacingError(
								Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_DATA_ERROR') ?? '',
								'EXCEPTION',
							),
						);
					}
				}
			}
		}

		$prepared = (new ExternalSource\Dataset\DatasetFieldsPreparation())->prepare($fields, $resultFile);
		$result->addErrors($prepared->getErrors());
		$result->setData($prepared->getData());

		return $result;
	}

	public function getCreateUrlAction(int $id): ?string
	{
		if ($this->getTableAccessChecker()->checksTables())
		{
			$restrictedDataset = ExternalSource\DatasetManager::getById($id);
			if (
				$restrictedDataset
				&& !$this->checkTableAccess(ActionDictionary::ACTION_BIC_TABLE_EDIT, (string)$restrictedDataset->getName())
			)
			{
				return null;
			}
		}

		if (!SupersetInitializer::isSupersetReady())
		{
			$this->addError(IntegrationErrorPresenter::present(
				[],
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_CREATE_URL_ERROR'),
			));

			return null;
		}

		$dataset = ExternalSource\DatasetManager::getById($id);
		if (!$dataset)
		{
			$this->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_NOT_FOUND_ERROR_MSGVER_1')));

			return null;
		}

		$supersetIntegration = new ExternalSource\SupersetIntegration();
		$getDatasetUrlResult = $supersetIntegration->getDatasetCreateUrl($dataset, false);
		if (!$getDatasetUrlResult->isSuccess())
		{
			$this->addError(IntegrationErrorPresenter::present(
				$getDatasetUrlResult->getErrors(),
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_CREATE_URL_ERROR'),
			));

			return null;
		}

		$editUrl = $getDatasetUrlResult->getData()['url'];

		$loginUrl = (new SupersetController())->getLoginUrl();
		if ($loginUrl)
		{
			$url = new Uri($loginUrl);
			$url->addParams([
				'next' => $editUrl,
			]);

			return $url->getLocator();
		}

		return $editUrl;
	}

	public function getCreateUrlByNameAction(string $tableName): ?string
	{
		if (
			$this->getTableAccessChecker()->checksTables()
			&& !$this->checkTableAccess(self::getCreateUrlByNameAccessAction($tableName), $tableName)
		)
		{
			return null;
		}

		if (!SupersetInitializer::isSupersetReady())
		{
			$this->addError(IntegrationErrorPresenter::present(
				[],
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_CREATE_URL_ERROR'),
			));

			return null;
		}

		$integrator = IntegratorFactory::getInstance();
		$response = $integrator->getDatasetCreateUrl($tableName);
		if ($response->hasErrors())
		{
			$this->addError(IntegrationErrorPresenter::present(
				$response->getErrors(),
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_CREATE_URL_ERROR'),
			));

			return null;
		}

		$editUrl = $response->getData()['url'] ?? null;
		if (!$editUrl)
		{
			return null;
		}

		$loginUrl = (new SupersetController())->getLoginUrl();
		if ($loginUrl)
		{
			$url = new Uri($loginUrl);
			$url->addParams([
				'next' => $editUrl,
			]);

			return $url->getLocator();
		}

		return $editUrl;
	}

	/**
	 * The section offers the link by name for a system table it lists; an external table is set up by its id,
	 * which asks for the right to edit it, and its name must not skip that check.
	 */
	private static function getCreateUrlByNameAccessAction(string $tableName): string
	{
		$isExternalTable = ExternalSource\Internal\ExternalDatasetTable::getCount(['=NAME' => $tableName]) > 0;

		return $isExternalTable ? ActionDictionary::ACTION_BIC_TABLE_EDIT : ActionDictionary::ACTION_BIC_TABLE_VIEW;
	}

	private function checkFile(ExternalSource\Type $type, array $file): Result
	{
		return (new ExternalSource\Dataset\DatasetFileValidator())->validate($type, $file);
	}

	private function checkIsFileEmpty(ExternalSource\Type $type, array $file): Result
	{
		return (new ExternalSource\Dataset\DatasetFileValidator())->checkEmpty($type, $file);
	}
}
