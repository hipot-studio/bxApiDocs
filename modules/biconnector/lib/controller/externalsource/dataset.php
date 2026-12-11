<?php

namespace Bitrix\BIConnector\Controller\ExternalSource;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Access\Service\TableGroupService;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\ExternalSource\Source\ConnectionFailureException;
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
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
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

	private const FILE_ROWS_LIMIT = 300000;
	private const LOG_FILE_SIZE_LIMIT_MB = 10;
	private const MAX_ERRORS_COUNT = 200;
	private const DATASET_NAME_MAX_LENGTH = 30;

	/**
	 * Manager error codes that carry a safe reason and may be re-published as a user-facing error.
	 * Any other manager error is treated as unexpected/internal and replaced with a generic message.
	 */
	private const SAFE_SAVE_ERROR_CODES = [
		'DATASET_ALREADY_EXIST',
		'DUPLICATE_FIELDS',
		'NAME_EXISTS',
		'NAME_FORMAT',
		'EXTERNAL_CODE_FORMAT',
	];

	private static array $fileMap = [
		'encoding' => 'encoding',
		'separator' => 'delimiter',
		'firstLineHeader' => 'hasHeaders',
	];

	private static array $datasetMap = [
		'id' => 'ID',
		'name' => 'NAME',
		'verboseName' => 'VERBOSE_NAME',
		'description' => 'DESCRIPTION',
		'externalCode' => 'EXTERNAL_CODE',
		'externalName' => 'EXTERNAL_NAME',
	];

	private ?TableAccessChecker $tableAccessChecker = null;

	private static array $fieldsMap = [
		'id' => 'ID',
		'type' => 'TYPE',
		'name' => 'NAME',
		'externalCode' => 'EXTERNAL_CODE',
		'visible' => 'VISIBLE',
		'description' => 'DESCRIPTION',
	];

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
	 * Reading from an external source requires the Use level on it. A CSV dataset has no source and follows
	 * the right to add external data, whatever source id the request names.
	 */
	private function checkSourceUseAccess(int $sourceId, ?string $type = null): bool
	{
		$isCsv = $type !== null && ExternalSource\Type::tryFrom($type) === ExternalSource\Type::Csv;
		$accessError = !$isCsv && $sourceId > 0
			? SourceAccessGuard::checkUse($sourceId)
			: SourceAccessGuard::checkAdd()
		;
		if ($accessError)
		{
			$this->addError($accessError);

			return false;
		}

		return true;
	}

	/**
	 * A stored table is read from its own connection by the rights on tables, as before the source axis.
	 * Another connection, or another table of it, is a new import and asks for the use of that connection.
	 * The editor names the connection either as a parameter or inside the fields; a request naming none
	 * reads the stored connection of the table.
	 */
	private function checkReadSourceAccess(int $datasetId, ?int $sourceId, array $fields): bool
	{
		$dataset = $datasetId > 0
			? ExternalSource\Internal\ExternalDatasetTable::getById($datasetId)->fetchObject()
			: null
		;
		$sourceId = (int)$sourceId ?: (int)($fields['connectionSettings']['connectionId'] ?? 0);
		$sourceId = $sourceId ?: (int)$dataset?->getSourceId();
		if ($sourceId <= 0 || ($dataset && self::isStoredTableOf($dataset, $sourceId, $fields)))
		{
			return true;
		}

		$accessError = SourceAccessGuard::checkUse($sourceId);
		if ($accessError)
		{
			$this->addError($accessError);

			return false;
		}

		return true;
	}

	private static function isStoredTableOf(
		ExternalSource\Internal\ExternalDataset $dataset,
		int $sourceId,
		array $fields,
	): bool
	{
		if ((int)$dataset->getSourceId() !== $sourceId)
		{
			return false;
		}

		$properties = $fields['datasetProperties'] ?? [];
		$stored = [
			'externalCode' => (string)$dataset->getExternalCode(),
			'externalName' => (string)$dataset->getExternalName(),
		];
		foreach ($stored as $code => $value)
		{
			if (isset($properties[$code]) && (string)$properties[$code] !== $value)
			{
				return false;
			}
		}

		return true;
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

	/**
	 * Adds dataset save errors (from DatasetManager::add/update) to the controller response.
	 *
	 * Known validation errors are re-published as user-facing ones so the user sees the real reason.
	 * Any other error is replaced with a generic localized message keeping the stable code,
	 * so raw ORM/SQL details never reach the client. Replaced errors go to the journal:
	 * DatasetManager does not log them itself and their real reason is stored nowhere else.
	 *
	 * @param Error[] $errors
	 * @param string $fallbackMessageCode
	 * @param string $fallbackCode
	 * @return void
	 */
	private function addDatasetSaveErrors(array $errors, string $fallbackMessageCode, string $fallbackCode): void
	{
		$knownErrors = [];
		$replacedErrors = [];
		foreach ($errors as $error)
		{
			if (in_array($error->getCode(), self::SAFE_SAVE_ERROR_CODES, true))
			{
				$knownErrors[] = new UserFacingError(
					$error->getMessage(),
					$error->getCode(),
					$error->getCustomData(),
				);
			}
			else
			{
				$replacedErrors[] = $error;
			}
		}

		if (!empty($replacedErrors))
		{
			Logger::logErrors($replacedErrors, ['FALLBACK_CODE' => $fallbackCode]);
		}

		if (!empty($knownErrors))
		{
			$this->addErrors($knownErrors);

			return;
		}

		$this->addError(new UserFacingError(Loc::getMessage($fallbackMessageCode), $fallbackCode));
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
		// A new table names its groups with the axis off as well: no table is left without a group. The
		// axis only narrows down the groups the user may pick.
		$groupIds = self::normalizeTableGroupIds($tableGroupIds);
		if (!$this->checkTableGroupsForAdd($groupIds))
		{
			return null;
		}

		if (!$sourceId)
		{
			$sourceId = (int)($fields['connectionSettings']['connectionId'] ?? 0);
		}
		if (!$this->checkSourceUseAccess($sourceId, $type))
		{
			return null;
		}

		if (ExternalSource\Type::tryFrom($type) === ExternalSource\Type::Csv)
		{
			// a CSV dataset belongs to no connection: a connection named in the request is not bound to it
			$sourceId = null;
			unset($fields['connectionSettings']);
		}
		elseif ($sourceId > 0 && !SourceAccessService::getInstance()->sourceExists($sourceId))
		{
			$this->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_SOURCE_NOT_FOUND') ?? '',
				'SOURCE_NOT_FOUND',
			));

			return null;
		}

		$checkBeforeAddResult = $this->checkAndPrepareBeforeAdd($type, $fields, $sourceId);
		if (!$checkBeforeAddResult->isSuccess())
		{
			$this->addErrors($checkBeforeAddResult->getErrors());

			return null;
		}

		$checkBeforeAddData = $checkBeforeAddResult->getData();
		$dataset = $checkBeforeAddData['dataset'];
		$datasetFields = $checkBeforeAddData['fields'];
		$datasetSettings = $checkBeforeAddData['settings'];

		if (
			$this->getTableAccessChecker()->isRestricted()
			&& !$this->getTableAccessChecker()->canTakeTableCode((string)$dataset['NAME'])
		)
		{
			$this->addTableAccessDeniedError();

			return null;
		}

		$addResult = ExternalSource\DatasetManager::add(
			$dataset,
			$datasetFields,
			$datasetSettings,
			$sourceId,
			$groupIds,
		);
		if (!$addResult->isSuccess())
		{
			if ($addResult->getErrorCollection()->getErrorByCode(TableGroupService::ERROR_TABLE_CODE_RESERVED))
			{
				$this->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_NAME_RESERVED_ERROR') ?? '',
						'TABLE_NAME_RESERVED',
					)
				);

				return null;
			}

			$this->addDatasetSaveErrors($addResult->getErrors(), 'BICONNECTOR_EXTERNAL_SOURCE_DATASET_ADD_ERROR_MSGVER_1', 'ADD_ERROR');

			return null;
		}

		$addResultData = $addResult->getData();

		$file = $checkBeforeAddData['file'];
		if ($file)
		{
			try
			{
				$importer = new FileImporter($addResultData['id'], $file);
				$importResult = $importer->import();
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

			$this->saveFileParsingSettings((int)$addResultData['id'], $type, $file);
		}

		return [
			'id' => $addResultData['id'],
			'name' => $addResultData['dataset']['NAME'],
		];
	}

	private function getTableAccessChecker(): TableAccessChecker
	{
		$this->tableAccessChecker ??= new TableAccessChecker();

		return $this->tableAccessChecker;
	}

	/**
	 * @param array $tableGroupIds Raw request value.
	 * @return int[] Positive group ids without repeats, in the order they came.
	 */
	private static function normalizeTableGroupIds(array $tableGroupIds): array
	{
		$groupIds = [];
		foreach ($tableGroupIds as $groupId)
		{
			$groupId = is_scalar($groupId) ? filter_var($groupId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
			if ($groupId !== false)
			{
				$groupIds[$groupId] = $groupId;
			}
		}

		return array_values($groupIds);
	}

	/**
	 * @param int[] $groupIds
	 */
	private function checkTableGroupsForAdd(array $groupIds): bool
	{
		if (empty($groupIds))
		{
			$this->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_GROUPS_REQUIRED_ERROR') ?? '',
					'TABLE_GROUP_REQUIRED',
				)
			);

			return false;
		}

		$checker = $this->getTableAccessChecker();
		// Under the axis a group that does not exist is refused as one without the right, so its existence
		// is not told to the user who sees it not.
		if (!$checker->isRestricted() && !$checker->doGroupsExist($groupIds))
		{
			$this->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_GROUPS_NOT_FOUND_ERROR') ?? '',
					'TABLE_GROUP_NOT_FOUND',
				)
			);

			return false;
		}

		if (!$checker->canUseEveryGroup(ActionDictionary::ACTION_BIC_TABLE_EDIT, $groupIds))
		{
			$this->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_TABLE_GROUPS_ACCESS_ERROR') ?? '',
					'TABLE_ACCESS_DENIED',
				)
			);

			return false;
		}

		return true;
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

	private function checkAndPrepareBeforeAdd(string $type, array $fields, ?int $sourceId = null): Result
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

		if (empty($dataset['NAME']))
		{
			$dataset['NAME'] = $this->getDefaultDatasetName($enumType);
		}

		if (mb_strlen($dataset['NAME']) > self::DATASET_NAME_MAX_LENGTH)
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage(
						'BICONNECTOR_EXTERNAL_SOURCE_DATASET_NAME_LONG_ERROR',
						['#MAX_LENGTH#' => self::DATASET_NAME_MAX_LENGTH],
					) ?? '',
					'NAME_LENGTH',
				),
			);
		}
		elseif (in_array($dataset['NAME'], ExternalSource\SupersetServiceIntegration::getTableList(), true))
		{
			$result->addError(
				new UserFacingError(
					Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_ALREADY_EXIST_ERROR_MSGVER_1') ?? '',
				),
			);
		}

		$dataset['TYPE'] = $enumType->value;
		$dataset['DATE_CREATE'] = new DateTime();
		$dataset['CREATED_BY_ID'] = $this->getCurrentUser()?->getId();

		if (empty($datasetFields))
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_FIELDS'), 'EMPTY_FIELDS'));
		}

		if (empty($datasetSettings))
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_SETTINGS'), 'EMPTY_SETTINGS'));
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

			$this->saveFileParsingSettings($id, $type, $file);
		}

		return [
			'id' => $id,
			'name' => $dataset['NAME'],
		];
	}

	/**
	 * Stores the settings the file was just parsed with.
	 *
	 * Called only after the import succeeded: the dataset row is written before the import and
	 * outside its transaction, so saving the settings any earlier would leave the form showing
	 * a delimiter the stored data was not parsed with as soon as the import fails.
	 */
	private function saveFileParsingSettings(int $datasetId, string $type, array $file): void
	{
		if ($type !== ExternalSource\Type::Csv->value)
		{
			return;
		}

		$saveResult = ExternalSource\DatasetManager::saveFileParsingSettings($datasetId, [
			'delimiter' => $file['delimiter'] ?? null,
			'encoding' => $file['encoding'] ?? null,
			'hasHeaders' => $file['hasHeaders'] ?? null,
		]);

		if ($saveResult->isSuccess())
		{
			return;
		}

		// The data is already imported and cannot be rolled back. Unsaved settings only mean the
		// form falls back to defaults, so this must not turn a finished import into a failed save.
		\CEventLog::Add([
			'SEVERITY' => \CEventLog::SEVERITY_WARNING,
			'AUDIT_TYPE_ID' => 'BICONNECTOR_CSV_PARSING_SETTINGS_SAVE_ERROR',
			'MODULE_ID' => 'biconnector',
			'ITEM_ID' => 'external_source',
			'DESCRIPTION' => Json::encode([
				'datasetId' => $datasetId,
				'errors' => $saveResult->getErrorMessages(),
			]),
		]);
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
			if (self::isSourceTableNotFound($e))
			{
				// The source already localized the message and it names only the requested table.
				$this->addError(new UserFacingError($e->getMessage(), self::ERROR_SOURCE_TABLE_NOT_FOUND));

				return null;
			}

			if ($e instanceof ConnectionFailureException && $isRestSourceDiagnosticsEnabled)
			{
				// The message is localized and names the address only, never its url or a foreign answer.
				$this->addError(new UserFacingError($e->getMessage(), $e->getFailure()->value, [
					'address' => $e->getAddress(),
					'status' => $e->getStatus(),
				]));

				return null;
			}

			Logger::logErrors([new Error($e->getMessage())], ['EXCEPTION_CODE' => $e->getCode()]);
			$errorMessage = Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_VIEW_ERROR');
			$this->addError(new UserFacingError($errorMessage));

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

	private static function isSourceTableNotFound(\Throwable $e): bool
	{
		return $e instanceof ArgumentException && $e->getParameter() === 'entityName';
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

		if ($file)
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
		$result = new Result();

		if (empty($viewData['data']))
		{
			if (ExternalSource\Type::tryFrom($type) === ExternalSource\Type::Csv)
			{
				$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_DATA_ERROR'), 'EMPTY_DATA'));
			}

			return $result;
		}

		$dataset = $preparedFields['dataset'];
		if (
			!empty($dataset['ID'])
			&& (int)$dataset['ID'] > 0
			&& ExternalSource\Type::tryFrom($type) === ExternalSource\Type::Csv
		)
		{
			$datasetFields = ExternalSource\DatasetManager::getDatasetFieldsById((int)$dataset['ID']);
			if ($datasetFields->count() !== count($viewData['data'][0]))
			{
				$result->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DIFFERENT_COUNT_FIELDS_ERROR_MSGVER_1') ?? '',
						'DIFFERENT_COUNT_FIELDS',
					),
				);

				return $result;
			}
		}

		return $result;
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

		$reader = ExternalSource\FileReader\Factory::getReader(Type::Csv, $file);
		$rulesMap = RulesProvider::getRules(Type::Csv, $datasetSettings);
		$validator = new ImportDataValidator($rulesMap, $datasetFields);
		$errorsCount = 0;
		$rowsCount = 0;
		$result = [];
		foreach ($reader->readAllRowsByOne() as $fileRowNumber => $row)
		{
			$rowsCount++;
			if ($rowsLimit !== null && $rowsCount > $rowsLimit)
			{
				break;
			}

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
				$rowNumber = $file['hasHeaders'] ? $rowsCount + 1 : $rowsCount;
				$result[$rowNumber] = self::addFileRowNumber($rowValidationResult->getErrors(), $fileRowNumber);
				$errorsCount += count($rowValidationResult->getErrors());
				if ($errorsCount > self::MAX_ERRORS_COUNT)
				{
					break;
				}
			}
		}

		return [
			'checkFileErrors' => $result,
		];
	}

	private static function addFileRowNumber(array $errors, int $fileRowNumber): array
	{
		return array_map(
			static fn(Error $error): Error => new Error(
				$error->getMessage(),
				$error->getCode(),
				[...(array)$error->getCustomData(), 'line' => $fileRowNumber],
			),
			$errors,
		);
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

	private static function isKnownFieldType(mixed $type): bool
	{
		return is_string($type) && FieldType::tryFrom($type) !== null;
	}

	private function prepareFields(array $fields): Result
	{
		$result = new Result();

		$fileProperties = $fields['fileProperties'] ?? [];
		$datasetProperties = $fields['datasetProperties'] ?? [];
		$datasetFields = $fields['fieldsSettings'] ?? [];
		$datasetSettings = $fields['dataFormats'] ?? [];

		$resultFile = [];
		$resultDataset = [];
		$resultDatasetFields = [];
		$resultDatasetSettings = [];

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

		if ($datasetProperties)
		{
			foreach ($datasetProperties as $code => $value)
			{
				if (isset(self::$datasetMap[$code]))
				{
					$resultDataset[self::$datasetMap[$code]] = $value;
				}
			}
		}

		if ($datasetFields)
		{
			foreach ($datasetFields as $field)
			{
				$tmpField = [];
				foreach ($field as $code => $value)
				{
					if (isset(self::$fieldsMap[$code]))
					{
						if ($code === 'visible')
						{
							$value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
						}

						$tmpField[self::$fieldsMap[$code]] = $value;
					}
				}

				if (array_key_exists('TYPE', $tmpField) && !self::isKnownFieldType($tmpField['TYPE']))
				{
					$result->addError(
						new UserFacingError(
							Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_UNKNOWN_FIELD_TYPE'),
							'UNKNOWN_FIELD_TYPE',
						),
					);

					return $result;
				}

				if ($tmpField)
				{
					$resultDatasetFields[] = $tmpField;
				}
			}
		}

		if ($datasetSettings)
		{
			foreach ($datasetSettings as $code => $value)
			{
				$fieldType = FieldType::tryFrom($code);
				if ($fieldType)
				{
					if ($fieldType === FieldType::Timezone && empty($value))
					{
						// Empty timezone means "local server time" and is stored implicitly.
						continue;
					}

					if (empty($value))
					{
						$value = match ($fieldType) {
							FieldType::Date => ExternalSource\Const\Date::Ymd_dash->value,
							FieldType::DateTime => ExternalSource\Const\DateTime::Ymd_dash_His_colon->value,
							FieldType::Double => ExternalSource\Const\DoubleDelimiter::DOT->value,
							FieldType::Money => ExternalSource\Const\MoneyDelimiter::DOT->value,
							// Unknown field type: keep the incoming value instead of failing on a new enum case.
							default => $value,
						};
					}
					elseif (
						$fieldType === FieldType::Date
						|| $fieldType === FieldType::DateTime
					)
					{
						$value = ExternalSource\Const\DateTimeFormatConverter::iso8601ToPhp($value);
					}

					$resultDatasetSettings[] = [
						'TYPE' => $code,
						'FORMAT' => $value,
					];
				}
			}
		}

		$result->setData([
			'file' => $resultFile,
			'dataset' => $resultDataset,
			'fields' => $resultDatasetFields,
			'settings' => $resultDatasetSettings,
		]);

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

	private function getDefaultDatasetName(ExternalSource\Type $type): string
	{
		if ($type === ExternalSource\Type::Csv)
		{
			$code = $type->value . '_table';
		}
		else
		{
			$code = "external_{$type->value}_table";
		}

		$dataset = ExternalSource\Internal\ExternalDatasetTable::getRow([
			'select' => ['NAME'],
			'filter' => ['%=NAME' => $code . '%'],
			'order' => ['ID' => 'DESC'],
		]);
		if ($dataset)
		{
			$currentCode = $dataset['NAME'];
			preg_match_all('/\d+$/', $currentCode, $matches);
			$number = (int)($matches[0][0] ?? 0) + 1;
			$code .= "_$number";
		}

		return $code;
	}

	private function checkFile(ExternalSource\Type $type, array $file): Result
	{
		$result = new Result();

		$isFileEmptyResult = $this->checkIsFileEmpty($type, $file);
		if (!$isFileEmptyResult->isSuccess())
		{
			$result->addErrors($isFileEmptyResult->getErrors());

			return $result;
		}

		$reader = ExternalSource\FileReader\Factory::getReader($type, $file);

		$row = $reader->getHeaders();
		if (!$row)
		{
			$row = $reader->readAllRowsByOne()->current();
		}

		if (!$row)
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_DATA_ERROR'), 'EMPTY_DATA'));

			return $result;
		}

		$rowNumber = 0;
		$valuesCount = count($row);
		foreach ($reader->readAllRowsByOne() as $row)
		{
			$rowNumber++;
			if ($rowNumber > self::FILE_ROWS_LIMIT)
			{
				$result->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_DATASET_MAX_ROWS') ?? '',
					),
				);

				break;
			}

			if ($valuesCount !== count($row))
			{
				$result->addError(
					new UserFacingError(
						Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_IMPORT_ERROR') ?? '',
					),
				);

				break;
			}
		}

		return $result;
	}

	private function checkIsFileEmpty(ExternalSource\Type $type, array $file): Result
	{
		$result = new Result();

		$reader = ExternalSource\FileReader\Factory::getReader($type, $file);

		$row = $reader->readAllRowsByOne();
		if (!$row->current())
		{
			$result->addError(new UserFacingError(Loc::getMessage('BICONNECTOR_EXTERNAL_SOURCE_EMPTY_DATA_ERROR'), 'EMPTY_DATA'));
		}

		return $result;
	}
}
