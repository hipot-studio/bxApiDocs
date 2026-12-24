<?php

namespace Bitrix\Bizproc\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;

class GlobalField extends Base
{
	public function deleteAction($fieldId, $mode, $documentType): array
	{
		$documentType = \CBPDocument::unSignDocumentType($documentType);
		if (!is_array($documentType) || !\CBPHelper::normalizeComplexDocumentId($documentType))
		{
			return ['error' => ErrorMessage::ACCESS_DENIED->getError()->getMessage()];
		}

		$fieldId = htmlspecialcharsback($fieldId);

		return match ($mode)
		{
			'variable' => $this->deleteVariable($fieldId, $documentType),
			'constant' => $this->deleteConstant($fieldId, $documentType),
			default => [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_MODE_NOT_DEFINED'
				),
			],
		};
	}

	private function deleteVariable($variableId, $documentType): array
	{
		$userId = (int)($this->getCurrentUser()->getId());
		$field = \Bitrix\Bizproc\Workflow\Type\GlobalVar::getFieldAccessDataById($variableId);
		$visibility = $field['Visibility'] ?? null;
		$canDelete = is_string($visibility)
			&& \Bitrix\Bizproc\Workflow\Type\GlobalVar::canUserUpdateByVisibility(
				$documentType,
				$userId,
				$visibility,
			)
		;
		if (!$canDelete)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_CANT_DELETE_VARIABLE_RIGHT'
				),
			];
		}

		$result = \Bitrix\Bizproc\Workflow\Type\GlobalVar::deleteIfVisibility($variableId, $visibility);
		if (!$result)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_CANT_DELETE_VARIABLE'
				),
			];
		}

		return ['status' => 'success'];
	}

	private function deleteConstant($constantId, $documentType): array
	{
		$userId = (int)($this->getCurrentUser()->getId());
		$field = \Bitrix\Bizproc\Workflow\Type\GlobalConst::getFieldAccessDataById($constantId);
		$visibility = $field['Visibility'] ?? null;
		$canDelete = is_string($visibility)
			&& \Bitrix\Bizproc\Workflow\Type\GlobalConst::canUserUpdateByVisibility(
				$documentType,
				$userId,
				$visibility,
			)
		;
		if (!$canDelete)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_CANT_DELETE_CONSTANT_RIGHT'
				),
			];
		}

		$result = \Bitrix\Bizproc\Workflow\Type\GlobalConst::deleteIfVisibility($constantId, $visibility);
		if (!$result)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_CANT_DELETE_CONSTANT'
				),
			];
		}

		return ['status' => 'success'];
	}

	public function upsertAction($fieldId, $property, $documentType, $mode): array
	{
		if (!is_string($documentType) && $documentType !== null)
		{
			return ['error' => ErrorMessage::ACCESS_DENIED->getError()->getMessage()];
		}

		$documentType = \CBPDocument::unSignDocumentType($documentType);
		if (!is_array($documentType) || !\CBPHelper::normalizeComplexDocumentId($documentType))
		{
			return ['error' => ErrorMessage::ACCESS_DENIED->getError()->getMessage()];
		}

		return match ($mode)
		{
			'variable' => $this->upsertVariable($fieldId, $property, $documentType),
			'constant' => $this->upsertConstant($fieldId, $property, $documentType),
			default => [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_MODE_NOT_DEFINED'
				),
			],
		};
	}

	private function upsertVariable($variableId, $property, $documentType): array
	{
		$userId = (int)($this->getCurrentUser()->getId());
		$field = \Bitrix\Bizproc\Workflow\Type\GlobalVar::getFieldAccessDataById($variableId);
		$visibility = $field['Visibility'] ?? $property['Visibility'] ?? 'GLOBAL';
		$canUpsert = $field === null
			? is_string($visibility)
				&& \Bitrix\Bizproc\Workflow\Type\GlobalVar::canUserCreate($documentType, $userId, $visibility)
			: is_string($visibility)
				&& \Bitrix\Bizproc\Workflow\Type\GlobalVar::canUserUpdateByVisibility(
					$documentType,
					$userId,
					$visibility,
				)
		;
		if (!$canUpsert)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_CANT_UPSERT_VARIABLE_RIGHT'
				),
			];
		}

		$property['Visibility'] = $visibility;
		$error = [];
		$value = $this->getDefaultValue($documentType, $property, $error, $field);
		if ($error)
		{
			return ['error' => $error[0]['message']];
		}
		$property['Default'] = $value ?? '';
		$property['Name'] = trim($property['Name']);

		try
		{
			$result = $field === null
				? \Bitrix\Bizproc\Workflow\Type\GlobalVar::insertByProperty($variableId, $property, $userId)
				: \Bitrix\Bizproc\Workflow\Type\GlobalVar::updateByPropertyIfVisibility(
					$variableId,
					$property,
					$visibility,
					$userId,
					$field,
				)
			;
		}
		catch (\Bitrix\Main\DB\DuplicateEntryException)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_LIB_WF_TYPE_GLOBALS_MANAGER_CAN_NOT_UPSERT'
				),
			];
		}

		if (!$result->isSuccess())
		{
			return [
				'error' => $result->getErrorMessages()[0],
			];
		}

		return ['status' => 'success'];
	}

	private function upsertConstant($constantId, $property, $documentType): array
	{
		$userId = (int)($this->getCurrentUser()->getId());
		$field = \Bitrix\Bizproc\Workflow\Type\GlobalConst::getFieldAccessDataById($constantId);
		$visibility = $field['Visibility'] ?? $property['Visibility'] ?? 'GLOBAL';
		$canUpsert = $field === null
			? is_string($visibility)
				&& \Bitrix\Bizproc\Workflow\Type\GlobalConst::canUserCreate($documentType, $userId, $visibility)
			: is_string($visibility)
				&& \Bitrix\Bizproc\Workflow\Type\GlobalConst::canUserUpdateByVisibility(
					$documentType,
					$userId,
					$visibility,
				)
		;
		if (!$canUpsert)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_CANT_UPSERT_CONSTANT_RIGHT'
				),
			];
		}

		$property['Visibility'] = $visibility;
		$error = [];
		$value = $this->getDefaultValue($documentType, $property, $error, $field);
		if ($error)
		{
			return ['error' => $error[0]['message']];
		}
		$property['Default'] = $value ?? '';
		$property['Name'] = trim($property['Name']);

		try
		{
			$result = $field === null
				? \Bitrix\Bizproc\Workflow\Type\GlobalConst::insertByProperty($constantId, $property, $userId)
				: \Bitrix\Bizproc\Workflow\Type\GlobalConst::updateByPropertyIfVisibility(
					$constantId,
					$property,
					$visibility,
					$userId,
					$field,
				)
			;
		}
		catch (\Bitrix\Main\DB\DuplicateEntryException)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_LIB_WF_TYPE_GLOBALS_MANAGER_CAN_NOT_UPSERT'
				),
			];
		}

		if (!$result->isSuccess())
		{
			return [
				'error' => $result->getErrorMessages()[0],
			];
		}

		return ['status' => 'success'];
	}

	/**
	 * The value of the request is parsed by the description of the stored field: the type, multiplicity and
	 * required flag the row has. The value of the request never gets into the description, or a file type
	 * would take its id as the default value of the field (File::acceptParametersFileIds).
	 */
	private function getDefaultValue($documentType, $property, &$error, ?array $storedField = null)
	{
		$error = [];
		$normalized = \Bitrix\Bizproc\FieldType::normalizeProperty($property);
		if ($storedField === null)
		{
			unset($normalized['Default']);
			$fieldType = $normalized;
		}
		else
		{
			$fieldType = [
				'Type' => $storedField['Type'] ?? '',
				'Multiple' => $storedField['Multiple'] ?? false,
				'Required' => $storedField['Required'] ?? false,
				'Default' => $storedField['Default'] ?? null,
				'Options' => $normalized['Options'],
			];
		}

		$runtime = \CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$documentService = $runtime->GetService("DocumentService");
		$value = $documentService->GetFieldInputValue(
			$documentType,
			$fieldType,
			'Default',
			$property,
			$error
		);

		return $value;
	}

	public function reloadAction($mode, $documentTypeSigned): array
	{
		$documentType = \CBPDocument::unSignDocumentType($documentTypeSigned);
		if (!is_array($documentType) || !\CBPHelper::normalizeComplexDocumentId($documentType))
		{
			return ['error' => ErrorMessage::ACCESS_DENIED->getError()->getMessage()];
		}

		$facade = match ($mode)
		{
			'variable' => \Bitrix\Bizproc\Workflow\Type\GlobalVar::class,
			'constant' => \Bitrix\Bizproc\Workflow\Type\GlobalConst::class,
			default => null,
		};

		if ($facade === null)
		{
			return [
				'error' => \Bitrix\Main\Localization\Loc::getMessage(
					'BIZPROC_CONTROLLER_GLOBALFIELD_MODE_NOT_DEFINED'
				),
			];
		}

		$userId = (int)($this->getCurrentUser()->getId());
		if (!$facade::canUserRead($documentType, $userId))
		{
			return ['error' => ErrorMessage::ACCESS_DENIED->getError()->getMessage()];
		}

		return ['list' => static::withVisibilityNames($facade::getAll($documentType), $facade, $documentType)];
	}

	/**
	 * A global value is named by its full signature `<visibility>: <name>` everywhere a caption is read
	 * back into a reference ({@see \Bitrix\Bizproc\Automation\Helper::getGlobalsMap}), while the records
	 * of the facade carry the code of the visibility only. Without the localized name of the visibility a
	 * consumer of the action cannot tell two values of one name apart.
	 */
	private static function withVisibilityNames(array $list, string $facade, array $documentType): array
	{
		$visibilityNames = $facade::getVisibilityFullNames($documentType);

		foreach ($list as $id => $property)
		{
			$list[$id]['VisibilityName'] = $visibilityNames[$property['Visibility'] ?? ''] ?? '';
		}

		return $list;
	}
}
