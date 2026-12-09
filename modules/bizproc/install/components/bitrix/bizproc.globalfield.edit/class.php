<?php

use Bitrix\Main\LoaderException;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc;
use Bitrix\Main\Localization\Loc;

class BizprocGlobalFieldEditComponent extends CBitrixComponent
{
	private const VAR_MODE = 'variable';
	private const CONST_MODE = 'constant';

	private $mode;

	public function onPrepareComponentParams($arParams): array
	{
		if (is_string($arParams['DOCUMENT_TYPE_SIGNED'] ?? null) && \Bitrix\Main\Loader::includeModule('bizproc'))
		{
			$arParams['DOCUMENT_TYPE_SIGNED'] = htmlspecialcharsback($arParams['DOCUMENT_TYPE_SIGNED']);
			$arParams['DOCUMENT_TYPE'] = CBPDocument::unSignDocumentType($arParams['DOCUMENT_TYPE_SIGNED']);
		}
		else
		{
			$arParams['DOCUMENT_TYPE'] = null;
		}

		$arParams['FIELD_ID'] = isset($arParams['FIELD_ID']) ? htmlspecialcharsback($arParams['FIELD_ID']) : null;
		$arParams['MODE'] = in_array($arParams['MODE'] ?? null, ['constant', 'variable']) ? $arParams['MODE'] : null;
		$arParams['SET_TITLE'] = (($arParams["SET_TITLE"] ?? 'Y') === 'N' ? 'N' : 'Y');
		$arParams['NAME'] = isset($arParams['NAME']) ? htmlspecialcharsback($arParams['NAME']) : null;

		return $arParams;
	}

	private function getTitle(bool $isNew): ?string
	{
		if ($this->mode === self::VAR_MODE)
		{
			if ($isNew)
			{
				return Loc::getMessage('BIZPROC_GLOBALFIELDS_EDIT_TITLE_VARIABLE_CREATE');
			}

			return Loc::getMessage('BIZPROC_GLOBALFIELDS_EDIT_TITLE_VARIABLE_EDIT');
		}

		if ($this->mode === self::CONST_MODE)
		{
			if ($isNew)
			{
				return Loc::getMessage('BIZPROC_GLOBALFIELDS_EDIT_TITLE_CONSTANT_CREATE');
			}

			return Loc::getMessage('BIZPROC_GLOBALFIELDS_EDIT_TITLE_CONSTANT_EDIT');
		}

		return '';
	}

	/**
	 * @throws LoaderException
	 */
	public function executeComponent()
	{
		global $APPLICATION;

		if (!\Bitrix\Main\Loader::includeModule('bizproc'))
		{
			static::showError(Loc::getMessage('BIZPROC_MODULE_NOT_INSTALLED'));

			return false;
		}

		if (empty($this->arParams['DOCUMENT_TYPE']))
		{
			return false;
		}

		$this->initMode();
		if (!$this->mode)
		{
			return false;
		}

		$manager = $this->mode === self::VAR_MODE
			? Bizproc\Workflow\Type\GlobalVar::class
			: Bizproc\Workflow\Type\GlobalConst::class
		;
		$documentType = $this->arParams['DOCUMENT_TYPE'];
		$userId = (int)\Bitrix\Main\Engine\CurrentUser::get()->getId();
		$id = (string)($this->arParams['~FIELD_ID'] ?? '');
		$property = null;
		if ($id !== '')
		{
			$property = $manager::getReadableById($id, $documentType, $userId);
			if ($property === null)
			{
				static::showError(Bizproc\Api\Enum\ErrorMessage::ACCESS_DENIED->getError()->getMessage());

				return false;
			}
		}

		$visibilityTypes = $this->getVisibilityTypes();
		if ($id === '')
		{
			$visibilityTypes = array_filter(
				$visibilityTypes,
				static fn(string $visibility): bool => $manager::canUserCreate($documentType, $userId, $visibility),
				ARRAY_FILTER_USE_KEY,
			);
			if (!$visibilityTypes)
			{
				static::showError(Bizproc\Api\Enum\ErrorMessage::ACCESS_DENIED->getError()->getMessage());

				return false;
			}
		}
		$canWrite = $id === '' || $manager::canUserUpdate($documentType, $userId, $id);
		$fieldValue = '';
		if (!$canWrite)
		{
			$fieldType = CBPRuntime::getRuntime()->getDocumentService()->getFieldTypeObject($documentType, $property);
			if ($fieldType)
			{
				$fieldValue = $fieldType->formatValue(
					$property['Default'], $property['Type'] === 'user' ? 'friendly' : 'printable',
				);
			}
		}

		if ($this->arParams['SET_TITLE'] === 'Y')
		{
			$title = $this->getTitle($id === '');
			$APPLICATION->SetTitle($title);
		}

		$this->arResult = [
			'fieldTypes' => $this->getFieldsTypes(),
			'fieldInfo' => $this->getFieldInfo($property),
			'fieldValue' => $fieldValue,
			'visibilityTypes' => $visibilityTypes,
			'visibilityNames' => $this->getVisibilityFullNames(),
			'disabled' => $this->arParams['FIELD_ID'] ? 'disabled' : '',
			'mode' => $this->mode,
			'canWrite' => $canWrite,
		];

		return $this->includeComponentTemplate();
	}

	private static function showError(string $message)
	{
		echo <<<HTML
			<div class="ui-alert ui-alert-danger ui-alert-icon-danger">
				<span class="ui-alert-message">{$message}</span>
			</div>
HTML;
	}

	private function initMode()
	{
		if ($this->arParams['MODE'] === self::CONST_MODE)
		{
			$this->mode = self::CONST_MODE;
		}
		elseif ($this->arParams['MODE'] === self::VAR_MODE)
		{
			$this->mode = self::VAR_MODE;
		}
		else
		{
			$this->mode = null;
		}
	}

	private function getFieldsTypes(): array
	{
		$baseTypes = Bizproc\FieldType::getBaseTypesMap();
		unset(
			$baseTypes[Bizproc\FieldType::INTERNALSELECT],
			$baseTypes[Bizproc\FieldType::FILE],
			$baseTypes[Bizproc\FieldType::CONDITIONGROUP],
			$baseTypes[Bizproc\FieldType::NODEREFERENCE],
		);

		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		$documentType = $this->arParams['DOCUMENT_TYPE'];
		$documentTypes = $documentService->GetDocumentFieldTypes($documentType);

		$fieldTypes = [];

		foreach ($documentTypes as $key => $value)
		{
			if ($key === 'UF:date')
			{
				$key = 'date';
			}
			if (!isset($baseTypes[$key]))
			{
				continue;
			}

			$fieldTypes[$key] = $value['Name'];
		}

		$availableTypes = $this->arParams['TYPES'] ?? null;

		if (!$availableTypes)
		{
			return $fieldTypes;
		}

		if (!is_array($availableTypes))
		{
			$availableTypes = [$availableTypes];
		}

		$types = [];
		foreach ($availableTypes as $type)
		{
			if (array_key_exists($type, $fieldTypes))
			{
				$types[$type] = $fieldTypes[$type];
			}
		}

		return $types;
	}

	private function getVisibilityTypes(): array
	{
		$documentType = $this->arParams['DOCUMENT_TYPE'];

		if ($this->mode === self::VAR_MODE)
		{
			return Bizproc\Workflow\Type\GlobalVar::getVisibilityShortNames($documentType);
		}
		if ($this->mode === self::CONST_MODE)
		{
			return Bizproc\Workflow\Type\GlobalConst::getVisibilityShortNames($documentType);
		}

		return [];
	}

	private function getFieldInfo(?array $property): array
	{
		$id = (string)$this->arParams['~FIELD_ID'];
		if (!$id)
		{
			$newProperty = [];
			if ($this->arParams['~NAME'])
			{
				$newProperty['Name'] = (string)$this->arParams['~NAME'];
			}
			if (isset($this->arParams['VISIBILITY']))
			{
				$newProperty['Visibility'] = (string)$this->arParams['VISIBILITY'];
			}

			return $newProperty;
		}

		if ($property['Type'] === 'user')
		{
			$property['Default'] = CBPHelper::UsersArrayToString(
				$property['Default'],
				null,
				$this->arParams['DOCUMENT_TYPE']
			);
		}

		return array_merge($property, ['id' => $id]);
	}

	private function getVisibilityFullNames(): array
	{
		$documentType = $this->arParams['DOCUMENT_TYPE'];

		if ($this->mode === self::VAR_MODE)
		{
			return Bizproc\Workflow\Type\GlobalVar::getVisibilityFullNames($documentType);
		}
		if ($this->mode === self::CONST_MODE)
		{
			return Bizproc\Workflow\Type\GlobalConst::getVisibilityFullNames($documentType);
		}

		return [];
	}
}
