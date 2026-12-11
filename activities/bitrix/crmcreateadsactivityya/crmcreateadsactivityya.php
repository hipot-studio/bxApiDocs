<?php

use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\YandexAudienceRobot;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Seo\Retargeting\AdsAudience;
use Bitrix\Seo\Retargeting\AdsAudienceConfig;
use Bitrix\Seo\Retargeting\Audience;
use Bitrix\Seo\Retargeting\Services\AudienceYandex;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

$runtime = CBPRuntime::GetRuntime();
$runtime->IncludeActivityFile('CBPCrmCreateAdsActivityVk');

class CBPCrmCreateAdsActivityYa extends CBPCrmCreateAdsActivityVk
{
	/** Settings saved before the robot appended contacts to segments have no version. */
	protected const SETTINGS_VERSION = 2;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties['settingsVersion'] = null;
	}

	protected static function getAdsType()
	{
		return 'yandex';
	}

	protected static function isRestricted(): bool
	{
		return false;
	}

	public function Execute()
	{
		if (!static::isAvailable())
		{
			$this->writeError(Loc::getMessage('CRM_CREATE_ADS_YA_IS_UNAVAILABLE') ?: 'Service is unavailable now.');

			return CBPActivityExecutionStatus::Closed;
		}

		if ((int)$this->settingsVersion < static::SETTINGS_VERSION)
		{
			$this->writeError(Loc::getMessage('CRM_CREATE_ADS_YA_RESAVE_SETTINGS'));

			return CBPActivityExecutionStatus::Closed;
		}

		return parent::Execute();
	}

	/**
	 * The robot needs the append mode of seo: an older seo would rewrite the whole segment.
	 */
	protected static function isAvailable(): bool
	{
		return
			Feature::enabled(YandexAudienceRobot::class)
			&& Loader::includeModule('seo')
			&& class_exists(Audience::class)
			&& defined(Audience::class . '::PARENT_ID_APPEND')
			&& method_exists(AdsAudience::class, 'checkAudienceAppendable')
		;
	}

	protected function reportInputError(string $code): void
	{
		$this->writeError(Loc::getMessage('CRM_CREATE_ADS_YA_ERROR_' . $code));
	}

	protected function prepareAudienceConfig(AdsAudienceConfig $config): void
	{
		$config->parentId = Audience::PARENT_ID_APPEND;
	}

	/**
	 * Without an authorized account the segment check may still pass by the cached list,
	 * while the queue refuses the contacts.
	 */
	protected function isProviderReady(array $provider): bool
	{
		return !empty($provider['HAS_AUTH']);
	}

	protected function reportEnqueueFailure(array $audience): void
	{
		$this->reportInputError('PROVIDER');
	}

	protected function canEnqueue(?string $clientId, array $audienceList): bool
	{
		$canEnqueue = true;
		foreach ($audienceList as $audience)
		{
			$audienceId = (string)$audience['id'];
			$result = $this->checkAudience(static::getAdsType(), $clientId ?: null, $audienceId);
			foreach ($result->getErrors() as $error)
			{
				$canEnqueue = false;
				$this->writeError($this->getAudienceErrorMessage((string)$error->getCode(), $audienceId));
			}
		}

		return $canEnqueue;
	}

	protected function checkAudience(string $type, ?string $clientId, string $audienceId): Result
	{
		return AdsAudience::checkAudienceAppendable($type, $clientId, $audienceId);
	}

	private function getAudienceErrorMessage(string $code, string $audienceId): string
	{
		$messageCode =
			$code === AudienceYandex::ERROR_CODE_MD5_NOT_SUPPORTED
				? 'CRM_CREATE_ADS_YA_MD5_NOT_SUPPORTED'
				: 'CRM_CREATE_ADS_YA_AUDIENCE_NOT_FOUND'
		;

		return (string)Loc::getMessage($messageCode, ['#AUDIENCE_ID#' => $audienceId]);
	}

	private function writeError(?string $message): void
	{
		$this->writeToTrackingService((string)$message, 0, CBPTrackingType::Error);
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = ''
	)
	{
		$dialog = parent::GetPropertiesDialog(
			$documentType,
			$activityName,
			$arWorkflowTemplate,
			$arWorkflowParameters,
			$arWorkflowVariables,
			$arCurrentValues,
			$formName,
			$popupWindow,
			$siteId
		);
		if (!$dialog instanceof PropertiesDialog)
		{
			return $dialog;
		}

		// The robot renders its own dialog files, not the ones of the parent robot.
		$dialog->setActivityFile(__FILE__);

		// Auto remove works for the robot only: segments are appended to and subtracted from.
		// The provider itself keeps the flag off, so the sender mailing does not offer it.
		$runtimeData = $dialog->getRuntimeData();
		$runtimeData['PROVIDER']['IS_SUPPORT_REMOVE_CONTACTS'] = true;
		$dialog->setRuntimeData($runtimeData);

		return $dialog;
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors
	)
	{
		$isSaved = parent::GetPropertiesDialogValues(
			$documentType,
			$activityName,
			$arWorkflowTemplate,
			$arWorkflowParameters,
			$arWorkflowVariables,
			$arCurrentValues,
			$arErrors
		);
		if (!$isSaved)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$currentActivity['Properties']['settingsVersion'] = static::SETTINGS_VERSION;

		return true;
	}
}
