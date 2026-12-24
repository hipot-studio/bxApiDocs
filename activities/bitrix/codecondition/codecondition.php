<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Main\Localization\Loc;

class CBPCodeCondition extends CBPActivityCondition
{
	public $condition = '';

	public function __construct($condition)
	{
		$this->condition = $condition;
	}

	public function Evaluate(CBPActivity $ownerActivity)
	{
		return Container::instance()->getEvalService()->evaluateCondition(
			$this->condition,
			$this,
			['ownerActivity' => $ownerActivity],
		);
	}

	public static function validateProperties($value = null, CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = [];

		if ($user === null || !$user->canWriteExecutableCode())
		{
			$arErrors[] = [
				'code' => 'perm',
				'message' => Loc::getMessage('BPCC_NO_PERMS'),
			];
		}

		return array_merge($arErrors, parent::validateProperties($value, $user));
	}

	public static function requiresAdminToAuthor()
	{
		return true;
	}

	public static function GetPropertiesDialog(
		$documentType,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$defaultValue,
		$arCurrentValues = null
	)
	{
		$runtime = CBPRuntime::GetRuntime();

		if (!is_array($arCurrentValues))
		{
			$arCurrentValues = ['php_code_condition' => ($defaultValue == null ? '' : $defaultValue)];
		}

		return $runtime->ExecuteResourceFile(
			__FILE__,
			'properties_dialog.php',
			['arCurrentValues' => $arCurrentValues]
		);
	}

	/**
	 * The editor of the type on the form built by the properties map of the branch. The code is offered only to the
	 * user who may write executable code; the saved code is handed anyway, to be shown read-only.
	 */
	public static function getMapEditor(array $documentType, mixed $value, array $context): ?array
	{
		$user = ($context['User'] ?? null) instanceof CBPWorkflowTemplateUser
			? $context['User']
			: new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser)
		;
		$canEdit = $user->canWriteExecutableCode();

		if (!$canEdit && $value === null)
		{
			return null;
		}

		$data = [];
		if (array_key_exists('Template', $context))
		{
			$data = [
				'CanEdit' => $canEdit,
				'Messages' => Loc::loadLanguageFile(__DIR__ . '/properties_dialog.php'),
			];
		}

		return [
			'Editor' => 'code',
			'Data' => $data,
			'Value' => $value === null ? null : ['php_code_condition' => ($value == null ? '' : $value)],
			'Offered' => $canEdit,
		];
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors
	)
	{
		$arErrors = [];

		if (
			!array_key_exists('php_code_condition', $arCurrentValues)
			|| $arCurrentValues['php_code_condition'] == ''
		)
		{
			$arErrors[] = [
				'code' => '',
				'message' => Loc::getMessage('BPCC_EMPTY_CODE'),
			];

			return null;
		}

		$arErrors = self::validateProperties(
			$arCurrentValues['php_code_condition'],
			new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser)
		);

		if (count($arErrors) > 0)
		{
			return null;
		}

		return $arCurrentValues['php_code_condition'];
	}
}
