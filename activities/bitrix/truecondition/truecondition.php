<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPTrueCondition extends CBPActivityCondition
{
	public $condition = true;

	public function __construct($condition)
	{
		$this->condition = $condition;
	}

	public function Evaluate(CBPActivity $ownerActivity)
	{
		return true; //$this->condition;
	}

	public static function ValidateProperties($value = null, CBPWorkflowTemplateUser $user = null)
	{
		return [];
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
		return "&nbsp;";
	}

	/**
	 * The editor of the type on the form built by the properties map of the branch: the type has nothing to edit.
	 */
	public static function getMapEditor(array $documentType, mixed $value, array $context): ?array
	{
		return [
			'Editor' => 'none',
			'Data' => [],
			'Value' => null,
			'Offered' => true,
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

		return true;
	}
}