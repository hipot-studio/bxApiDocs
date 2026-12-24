<?php

namespace Bitrix\Bizproc\Activity;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Config\FieldsFrameworkFeature;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDeclarations;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\Service\RequiredSettingsService;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\IO\File;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

abstract class BaseActivity extends \CBPActivity
{
	protected static $requiredModules = [];
	protected $preparedProperties = [];

	/**
	 * How the check of required settings reads the values while the save of a settings form checks them, by the class
	 * of the activity: `hiddenKeys` are the keys of the settings the save hid, the only hidden ones, their values are
	 * already cleared; `missingKeys` are the inputs of `RequiredWhen` the form did not send, read with no value;
	 * `emptyKeys` are those the form sent as the empty string the input allows, read as that string.
	 *
	 * @var array<class-string, array{hiddenKeys: array, missingKeys: array, emptyKeys: array}>
	 */
	private static array $formRequiredCheckContexts = [];

	public function __get($name)
	{
		return $this->preparedProperties[$name] ?? parent::__get($name);
	}

	public function execute()
	{
		if (!static::checkModules())
		{
			return \CBPActivityExecutionStatus::Closed;
		}
		$this->prepareProperties();

		$collector = $this->workflow?->getRuntime()->getNodeDataCollector($this->workflow->getInstanceId());
		$collector?->captureActivityInputs($this, $this->preparedProperties);

		$errorCollection = $this->checkProperties();
		if ($errorCollection->isEmpty())
		{
			$errorCollection = $this->internalExecute();
		}

		if ($this instanceof NodeFailureReporter)
		{
			$reported = false;
			foreach ($errorCollection as $error)
			{
				if ($reported)
				{
					$this->logError($error->getMessage());

					continue;
				}

				$this->fail($error);
				$reported = true;
			}
		}
		else
		{
			foreach ($errorCollection as $error)
			{
				$this->logError($error->getMessage());
			}
		}

		// A failed action must not report success: a succeeded one is what lets the flow follow its output link.
		return $errorCollection->isEmpty()
			? \CBPActivityExecutionStatus::Closed
			: \CBPActivityExecutionStatus::Cancelled
		;
	}

	protected function prepareProperties(): void
	{
		$fieldsMap = static::getPropertiesDialogMap();

		foreach (array_keys($this->arProperties) as $propertyId)
		{
			$propertyValue = $this->getRawProperty($propertyId);

			$type = '';
			if (isset($this->arPropertiesTypes) && isset($this->arPropertiesTypes[$propertyId]))
			{
				$type = $this->arPropertiesTypes[$propertyId]['Type'] ?? '';
			}
			if (!$type && isset($fieldsMap[$propertyId]))
			{
				$type = $fieldsMap[$propertyId]['Type'] ?? '';
			}

			$parsedValue = $this->ParseValue($propertyValue);
			$this->captureInputValue((string)$propertyId, $parsedValue, $propertyValue);
			$this->preparedProperties[$propertyId] = $this->convertPropertyValue($type, $parsedValue);
		}
	}

	protected function convertPropertyValue(string $type, $value)
	{
		if ($value === null)
		{
			return null;
		}

		switch ($type)
		{
			case FieldType::INT:
				if (is_array($value))
				{
					if (count($value) === 1)
					{
						$value = array_shift($value);
					}
					else
					{
						$value = 0;
						// to avoid situation when casting array to int returns 1 (element with such ID can exist)
						// and other situations when value can be ambiguous so it's impossible to cast it to int
					}
				}
				return (int)$value;

			case FieldType::BOOL:
				return \CBPHelper::getBool($value);

			case FieldType::DOUBLE:
				return (float)$value;

			default:
				return $value;
		}
	}

	protected function checkProperties(): ErrorCollection
	{
		return new ErrorCollection();
	}

	protected function internalExecute(): ErrorCollection
	{
		return new ErrorCollection();
	}

	protected function logError(string $message = '', int $userId = 0): void
	{
		$this->log($message, $userId, \CBPTrackingType::Error);
	}

	protected function log(string $message = '', int $userId = 0, int $type = -1): void
	{
		$this->WriteToTrackingService($message, $userId, $type);
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$workflowTemplate,
		$workflowParameters,
		$workflowVariables,
		$currentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = ''
	)
	{
		if (!static::checkModules())
		{
			return false;
		}

		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(static::getFileName(), [
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $workflowTemplate,
			'workflowParameters' => $workflowParameters,
			'workflowVariables' => $workflowVariables,
			'currentValues' => $currentValues,
			'formName' => $formName,
			'siteId' => $siteId
		]);

		$dialog
			->setMapCallback([static::class, 'getPropertiesDialogMap'])
			->setRuntimeData(static::getRuntimeData())
		;

		if (!static::hasRenderer())
		{
			$dialog->setRenderer([static::class, 'renderPropertiesDialog']);
		}

		return $dialog;
	}

	private static function hasRenderer(): bool
	{
		$dir = Path::getDirectory(Path::normalize(static::getFileName()));

		return
			File::isFileExists(Path::combine($dir, 'properties_dialog.php'))
			|| File::isFileExists(Path::combine($dir, 'robot_properties_dialog.php'))
		;
	}

	public static function renderPropertiesDialog(PropertiesDialog $dialog)
	{
		$propertiesDialogHtml = '';
		$isRobot = $dialog->getDialogFileName() === 'robot_properties_dialog.php';
		foreach ($dialog->getMap() as $field)
		{
			$propertiesDialogHtml .=
				$isRobot
					? static::renderRobotProperty($dialog, $field)
					: static::renderBizprocProperty($dialog, $field)
			;
		}

		return $propertiesDialogHtml;
	}

	protected static function renderBizprocProperty(PropertiesDialog $dialog, array $field): string
	{
		$controlHtml = $dialog->renderFieldControl(
			$field,
			$dialog->getCurrentValue($field),
			true,
			FieldType::RENDER_MODE_DESIGNER
		);

		return sprintf(
			'<tr><td align="right" width="40%%">%s:</td><td width="60%%">%s</td></tr>',
			htmlspecialcharsbx($field['Name']),
			$controlHtml
		);
	}

	protected static function renderRobotProperty(PropertiesDialog $dialog, array $field): string
	{
		$propertyHtml = '
			<div class="bizproc-automation-popup-settings">
				<span class="bizproc-automation-popup-settings-title bizproc-automation-popup-settings-title-autocomplete">
					%s:
				</span>
				%s
			</div>
		';

		return sprintf(
			$propertyHtml,
			htmlspecialcharsbx($field['Name']),
			$dialog->renderFieldControl($field, $dialog->getCurrentValue($field))
		);
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors
	): bool
	{
		if (!static::checkModules())
		{
			return false;
		}

		$dialog = new PropertiesDialog(static::getFileName(), [
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $workflowTemplate,
			'workflowParameters' => $workflowParameters,
			'workflowVariables' => $workflowVariables,
			'currentValues' => $currentValues,
		]);

		$propertiesMap = static::getPropertiesDialogMap($dialog);
		$dependentSettingsErrors = [];
		$hiddenSettingKeys = [];
		if (is_array($currentValues) && FieldsFrameworkFeature::isEnabled())
		{
			$dialog->setCurrentValues(
				static::applyDependentSettings(
					$propertiesMap,
					$currentValues,
					$dependentSettingsErrors,
					$hiddenSettingKeys,
				)
			);
		}

		$extractingResult = static::extractPropertiesValues(
			$dialog,
			self::withoutRequiredWhileExtracting($propertiesMap, $hiddenSettingKeys),
		);
		if (!$extractingResult->isSuccess())
		{
			foreach ($extractingResult->getErrors() as $error)
			{
				$errors[] = [
					'code' => $error->getCode(),
					'message' => $error->getMessage(),
					'parameter' => $error->getCustomData(),
				];
			}
		}
		else
		{
			self::$formRequiredCheckContexts[static::class] = [
				'hiddenKeys' => $hiddenSettingKeys,
				...self::readRequiredWhenInputsOfForm(
					$propertiesMap,
					$extractingResult->getData(),
					(array)$dialog->getCurrentValues(),
				),
			];
			try
			{
				$errors = static::ValidateProperties(
					$extractingResult->getData(),
					new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser)
				);
			}
			finally
			{
				unset(self::$formRequiredCheckContexts[static::class]);
			}
		}
		array_push($errors, ...$dependentSettingsErrors);

		if ($errors)
		{
			return false;
		}

		$currentActivity = &\CBPWorkflowTemplateLoader::FindActivityByName(
			$workflowTemplate,
			$activityName
		);
		$currentActivity['Properties'] = $extractingResult->getData();

		return true;
	}

	/**
	 * The map the form is extracted by: a setting with `RequiredWhen` or hidden by the save is not required while
	 * extracted, since a type may refuse an empty required value before the common check judges it by the extracted
	 * values. Other settings keep `Required` as declared.
	 */
	private static function withoutRequiredWhileExtracting(array $propertiesMap, array $hiddenKeys): array
	{
		$hidden = array_fill_keys($hiddenKeys, true);
		foreach ($propertiesMap as $key => $property)
		{
			if (is_array($property) && (isset($hidden[$key]) || array_key_exists('RequiredWhen', $property)))
			{
				$propertiesMap[$key]['Required'] = false;
			}
		}

		return $propertiesMap;
	}

	/**
	 * Inputs of `RequiredWhen` as the form sent them, for the check of required settings only: an input the form did
	 * not send, neither its field nor `<FieldName>_text`, has no value and takes its `Default`; the empty string the
	 * form sent and the input allows stays that string, though a select extracts its empty option as no value: an enum
	 * allows it when `Allowed` lists it, an input without `Allowed` (id, string) always allows it.
	 * A multiple setting with nothing marked sends nothing either: it keeps the empty list it is extracted as.
	 *
	 * @return array{missingKeys: array, emptyKeys: array}
	 */
	private static function readRequiredWhenInputsOfForm(
		array $propertiesMap,
		array $extractedValues,
		array $currentValues,
	): array
	{
		$missingKeys = [];
		$emptyKeys = [];
		foreach ($propertiesMap as $property)
		{
			$requiredWhen = is_array($property) ? SettingDeclarations::fromProperty($property)->requiredWhen : null;
			foreach ($requiredWhen?->inputs ?? [] as $key => $input)
			{
				$fieldName = $input->fieldName;
				$textName = $fieldName . '_text';
				$text = $currentValues[$textName] ?? null;
				if (
					!array_key_exists($fieldName, $currentValues)
					&& !array_key_exists($textName, $currentValues)
					&& !self::isMultipleProperty($propertiesMap[$key] ?? null)
				)
				{
					$missingKeys[$key] = $key;
				}
				elseif (
					($currentValues[$fieldName] ?? null) === ''
					&& ($text === null || $text === '')
					&& ($extractedValues[$key] ?? null) === null
					&& $input->allowsEmptyString()
				)
				{
					$emptyKeys[$key] = $key;
				}
			}
		}

		return ['missingKeys' => array_values($missingKeys), 'emptyKeys' => array_values($emptyKeys)];
	}

	private static function isMultipleProperty(mixed $property): bool
	{
		return is_array($property) && \CBPHelper::getBool($property['Multiple'] ?? null);
	}

	protected static function extractPropertiesValues(PropertiesDialog $dialog, array $fieldsMap): Result
	{
		$result = new Result();

		$properties = [];
		$errors = [];
		$currentValues = $dialog->getCurrentValues();
		$documentService = static::getDocumentService();

		foreach ($fieldsMap as $propertyKey => $fieldProperties)
		{
			$field = $documentService->getFieldTypeObject($dialog->getDocumentType(), $fieldProperties);
			if ($field)
			{
				$properties[$propertyKey] = $field->extractValue(
					['Field' => $fieldProperties['FieldName']],
					$currentValues,
					$errors
				);
			}
			else
			{
				$properties[$propertyKey] = $documentService->getFieldInputValue(
					$dialog->getDocumentType(),
					$fieldProperties,
					['Field' => $fieldProperties['FieldName']],
					$currentValues,
					$errors
				);
			}
		}

		if ($errors)
		{
			foreach ($errors as $error)
			{
				$result->addError(
					new Error(
						$error['message'] ?? '',
						$error['code'] ?? '',
						$error['parameter'] ?? ''
					)
				);
			}
		}
		else
		{
			$result->setData($properties);
		}

		return $result;
	}

	abstract protected static function getFileName(): string;

	public static function validateProperties($testProperties = [], ?\CBPWorkflowTemplateUser $user = null)
	{
		$errors = [];

		if (!static::checkModules())
		{
			return $errors;
		}

		$values = is_array($testProperties) ? $testProperties : [];
		$formContext = self::$formRequiredCheckContexts[static::class] ?? null;
		foreach ($formContext['missingKeys'] ?? [] as $key)
		{
			unset($values[$key]);
		}
		foreach ($formContext['emptyKeys'] ?? [] as $key)
		{
			if (array_key_exists($key, $values) && $values[$key] === null)
			{
				$values[$key] = '';
			}
		}

		$errors = static::createRequiredSettingsService()->validate(
			static::getPropertiesDialogMap(),
			$values,
			$formContext['hiddenKeys'] ?? null,
		);

		return array_merge($errors, parent::ValidateProperties($testProperties, $user));
	}

	protected static function createRequiredSettingsService(): RequiredSettingsService
	{
		return new RequiredSettingsService();
	}

	protected static function checkModules(): bool
	{
		foreach (static::$requiredModules as $module)
		{
			if (!Loader::includeModule($module))
			{
				return false;
			}
		}

		return true;
	}

	protected static function getDocumentService(): \CBPDocumentService
	{
		return \CBPRuntime::GetRuntime(true)->getDocumentService();
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return [];
	}

	protected static function getRuntimeData(): array
	{
		return [];
	}

	final protected function setProperty(string $key, mixed $value = null): void
	{
		$this->arProperties[$key] = $value;
		$this->preparedProperties[$key] = $value;
	}

	protected function writeOutputProperty(string $name, mixed $value): void
	{
		$this->setProperty($name, $value);
	}
}
