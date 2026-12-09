<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\BaseType\ValueRule;
use Bitrix\Main;

class CBPRandomStringActivity extends CBPActivity implements IBPConfigurableActivity
{
	private ?int $appliedLength = null;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = array(
			"Title" => "",
			"StringLength" => 5,
			"Alphabet" => [],

			//return
			'ResultString' => ''
		);

		$this->SetPropertiesTypes([
			'ResultString' => ['Type' => 'string']
		]);
	}

	protected function ReInitialize()
	{
		parent::ReInitialize();
		$this->ResultString = '';
	}

	public function Execute()
	{
		$this->appliedLength = self::normalizeLength($this->StringLength) ?? 5;

		$alphabet = 0;
		foreach ((array) $this->Alphabet as $alp)
		{
			$alphabet |= (int)$alp;
		}

		if (!$alphabet)
		{
			$alphabet = Main\Security\Random::ALPHABET_NUM;
		}

		$this->ResultString = Main\Security\Random::getStringByAlphabet($this->appliedLength, $alphabet);
		$this->logDebug();

		return CBPActivityExecutionStatus::Closed;
	}

	private static function normalizeLength(mixed $value): ?int
	{
		if (is_array($value))
		{
			$value = $value ? reset($value) : null;
			if (!is_scalar($value))
			{
				return null;
			}
		}

		// Compared before the cast: a value beyond the integer limit would overflow it
		if (is_numeric($value))
		{
			if ($value > 1000)
			{
				return 1000;
			}

			return $value >= 1 ? (int)$value : null;
		}

		$length = (int)$value;
		if ($length <= 0)
		{
			return null;
		}

		return min($length, 1000);
	}

	public static function ValidateProperties($arTestProperties = array(), CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = array();

		if (empty($arTestProperties["StringLength"]))
		{
			$arErrors[] = array(
				"code" => "StringLength",
				"message" => GetMessage("BPRNDSA_EMPTY_SIZE"),
			);
		}
		if (empty($arTestProperties["Alphabet"]))
		{
			$arErrors[] = array(
				"code" => "Alphabet",
				"message" => GetMessage("BPRNDSA_EMPTY_ALPHABET"),
			);
		}

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables, $arCurrentValues = null, $formName = "", $popupWindow = null, $siteId = '')
	{
		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(__FILE__, array(
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId
		));

		$dialog->setMap(static::getPropertiesMap($documentType));

		return $dialog;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			'StringLength' => [
				'Name' => GetMessage('BPRNDSA_SIZE_NAME'),
				'FieldName' => 'string_length',
				'Type' => 'int',
				'Required' => true,
				'Default' => 5,
			],
			'Alphabet' => [
				'Name' => GetMessage('BPRNDSA_ALPHABET_NAME'),
				'FieldName' => 'alphabet',
				'Type' => 'select',
				'Required' => true,
				'Options' => [
					Main\Security\Random::ALPHABET_NUM => GetMessage('BPRNDSA_ALPHABET_NUM'),
					Main\Security\Random::ALPHABET_ALPHALOWER => GetMessage('BPRNDSA_ALPHABET_ALPHALOWER'),
					Main\Security\Random::ALPHABET_ALPHAUPPER => GetMessage('BPRNDSA_ALPHABET_ALPHAUPPER'),
					Main\Security\Random::ALPHABET_SPECIAL => GetMessage('BPRNDSA_ALPHABET_SPECIAL'),
				],
				'Default' => Main\Security\Random::ALPHABET_NUM,
				'AllowSelection' => false,
				'Multiple' => true
			],
		];
	}

	public function logDebug()
	{
		if (!$this->workflow->isDebug())
		{
			return;
		}

		$debugInfo = $this->getDebugInfo([
			'StringLength' => $this->appliedLength,
			'Alphabet' => $this->Alphabet,
		]);

		$debugInfo += $this->getDebugInfo(['ResultString' => $this->ResultString], [
			'ResultString' =>[
				'Name' => Main\Localization\Loc::getMessage('BPRNDSA_RESULT_STRING'),
				'Type' => 'string',
			]
		]);

		$this->writeDebugInfo($debugInfo);
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables, $arCurrentValues, &$errors)
	{
		$errors = [];
		$lengthMap = static::getPropertiesMap($documentType)['StringLength'];
		$lengthMap['Settings'] = [ValueRule::SETTINGS_KEY => [ValueRule::MIN => 1, ValueRule::MAX => 1000]];
		$lengthField = CBPRuntime::getRuntime()->getDocumentService()->getFieldTypeObject($documentType, $lengthMap);
		$length = $lengthField->extractValue(['Field' => $lengthMap['FieldName']], $arCurrentValues, $errors);

		$properties = array(
			"StringLength" => $length,
			"Alphabet" => (array) $arCurrentValues["alphabet"],
		);
		if ($errors)
		{
			return false;
		}

		$errors = self::ValidateProperties($properties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		if (count($errors) > 0)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$currentActivity["Properties"] = $properties;

		return true;
	}
}