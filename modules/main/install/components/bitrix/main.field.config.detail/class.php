<?php

if(!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Engine;
use Bitrix\Main\Error;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\LanguageTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserField\ConfigComponent;
use Bitrix\Main\UserField\Engine\SettingsArea;
use Bitrix\Main\UserField\UserFieldAccess;
use Bitrix\Main\UserFieldLangTable;
use Bitrix\Main\UserFieldTable;
use Bitrix\UI\Toolbar\Facade\Toolbar;

class MainUfDetailComponent extends ConfigComponent implements Engine\Contract\Controllerable
{
	protected const DEFAULT_USER_TYPE_ID = 'string';
	protected const DEFAULT_SORT = 100;

	protected $fieldId;
	protected $data;

	protected function init(): void
	{
		parent::init();

		if(!$this->errorCollection->isEmpty())
		{
			return;
		}

		$fieldId = (int) (!empty($this->arParams['fieldId']) ? $this->arParams['fieldId'] : Application::getInstance()->getContext()->getRequest()->get('fieldId'));
		if($fieldId > 0)
		{
			if(!$this->access->canRead($fieldId))
			{
				$this->errorCollection[] = $this->getAccessDeniedError();
				return;
			}
			$this->data = UserFieldTable::getFieldData($fieldId);
			if(!is_array($this->data))
			{
				$this->errorCollection[] = new Error(Loc::getMessage('MAIN_FIELD_CONFIG_DETAIL_FIELD_NOT_FOUND_ERROR'));
			}
			else
			{
				$this->entityId = $this->data['ENTITY_ID'];
			}
		}
		else
		{
			$this->entityId = !empty($this->arParams['entityId']) ? $this->arParams['entityId'] : Application::getInstance()->getContext()->getRequest()->get('entityId');
			if(empty($this->entityId))
			{
				$this->errorCollection[] = new Error(Loc::getMessage('MAIN_FIELD_CONFIG_DETAIL_NO_ENTITY_ID_ERROR'));
			}
		}
	}

	public function executeComponent()
	{
		$this->init();
		if(!$this->errorCollection->isEmpty())
		{
			$this->arResult['errors'] = $this->errorCollection->toArray();
			$this->includeComponentTemplate();

			return;
		}
		if(Loader::includeModule('ui'))
		{
			Toolbar::deleteFavoriteStar();
		}

		$this->arResult['field'] = $this->prepareField();
		$this->arResult['form'] = $this->prepareForm($this->arResult['field']);
		$this->arResult['types'] = $this->getUserTypes();
		$userTypeId = $this->arResult['field']['USER_TYPE_ID'];
		if ($this->arResult['field']['ID'] > 0 && !isset($this->arResult['types'][$userTypeId]))
		{
			global $USER_FIELD_MANAGER;
			$currentType = $USER_FIELD_MANAGER->GetUserType($userTypeId);
			if (is_array($currentType))
			{
				$this->arResult['types'][$userTypeId] = $currentType;
			}
		}

		$this->arResult['settingsRendererAvailableByType'] = [];
		foreach ($this->arResult['types'] as $typeId => $type)
		{
			$this->arResult['settingsRendererAvailableByType'][$typeId] =
				!empty($type['CLASS_NAME']) && is_callable([$type['CLASS_NAME'], 'renderField']);
		}
		$this->arResult['settingsRendererAvailable'] =
			$this->arResult['settingsRendererAvailableByType'][$userTypeId] ?? false;
		$contextParams = array_key_exists('contextParams', $this->arParams)
			? $this->arParams['contextParams']
			: Application::getInstance()->getContext()->getRequest()->get('contextParams');
		$this->arResult['jsParams'] = [
			'id' => $this->arResult['field']['ID'],
			'moduleId' => $this->moduleId,
			'contextParams' => is_array($contextParams) ? $contextParams : [],
		];

		if($this->arResult['field']['ID'] > 0)
		{
			$this->arResult['title'] = Loc::getMessage('MAIN_FIELD_CONFIG_DETAIL_TITLE_EDIT');
		}
		else
		{
			$this->arResult['title'] = Loc::getMessage('MAIN_FIELD_CONFIG_DETAIL_TITLE_ADD');
		}
		$this->setTitle($this->arResult['title']);

		$this->includeComponentTemplate();
	}

	protected function prepareField(): array
	{
		if(is_array($this->data))
		{
			return $this->data;
		}

		return $this->applyDefaultSettings([
			'ID' => 0,
			'MANDATORY' => 'N',
			'MULTIPLE' => 'N',
			'SHOW_FILTER' => 'E',
			'SHOW_IN_LIST' => 'Y',
			'IS_SEARCHABLE' => 'Y',
			'ENTITY_ID' => $this->entityId,
			'USER_TYPE_ID' => static::DEFAULT_USER_TYPE_ID,
			'FIELD_NAME' => $this->generateFieldName(),
			'SORT' => static::DEFAULT_SORT,
			'EDIT_FORM_LABEL' => [
				Loc::getCurrentLang() => Loc::getMessage('MAIN_FIELD_CONFIG_DETAIL_DEFAULT_LABEL'),
			],
		]);
	}

	protected function prepareForm(array $field): array
	{
		$form = [];
		$entity = UserFieldTable::getEntity();
		$labelsEntity = UserFieldLangTable::getEntity();

		$labelTitle = $labelsEntity->getField('EDIT_FORM_LABEL')->getTitle();

		$languages = $this->getLanguages();
		foreach ($languages as $language)
		{
			$form['editFormLabel'][] = [
				'label' => $labelTitle,
				'language' => $language,
			];

			$form['editFormTooltip'][] = [
				'label' => Loc::getMessage(
					'MAIN_FIELD_CONFIG_TOOLTIP_TEXT_MULTILANG',
					[
						'#LANGUAGE_NAME#' => $language['name'],
					],
				),
				'language' => $language,
			];
		}

		$form['generalTooltipLabel'] = Loc::getMessage('MAIN_FIELD_CONFIG_TOOLTIP_TEXT');

		$form['fieldName'] = [
			'label' => $entity->getField('FIELD_NAME')->getTitle(),
			'prefix' => $this->getFieldPrefix(),
		];
		$form['sort'] = [
			'label' => $entity->getField('SORT')->getTitle(),
		];
		$form['multiple'] = [
			'label' => $entity->getField('MULTIPLE')->getTitle(),
		];
		$form['mandatory'] = [
			'label' => $entity->getField('MANDATORY')->getTitle(),
		];
		$form['showFilter'] = [
			'label' => $entity->getField('SHOW_FILTER')->getTitle(),
		];
		$form['isSearchable'] = [
			'label' => $entity->getField('IS_SEARCHABLE')->getTitle(),
		];
		$form['userTypeId'] = [
			'label' => $entity->getField('USER_TYPE_ID')->getTitle(),
		];
		$settingsArea = new SettingsArea($field);
		$form['settings'] = [
			'label' => $entity->getField('SETTINGS')->getTitle(),
			'html' => $settingsArea->getHtml(),
		];

		return $form;
	}

	protected function getLanguages(): array
	{
		$currentLanguageId = Loc::getCurrentLang();
		$isCurrentLanguageFound = false;
		$languages = [];
		$list = LanguageTable::getList([
			'order' => ['SORT' => 'ASC'],
		])->fetchAll();
		foreach($list as $item)
		{
			$language = [
				'name' => $item['NAME'],
				'id' => $item['LID'],
			];

			if($item['LID'] === $currentLanguageId)
			{
				$language['isCurrent'] = true;
				$isCurrentLanguageFound = true;
			}

			$languages[] = $language;
		}

		if(!$isCurrentLanguageFound)
		{
			$languages[0]['isCurrent'] = true;
		}

		return $languages;
	}

	public function configureActions(): array
	{
		return [];
	}

	public function getSettingsAction(string $userTypeId, ?string $entityId = null, ?string $moduleId = null): Engine\Response\HtmlContent
	{
		$entityId = $entityId !== '' ? $entityId : null;
		$moduleId = $moduleId !== '' ? $moduleId : null;

		$field = [
			'USER_TYPE_ID' => $userTypeId,
		];

		if ($entityId !== null)
		{
			$field['ENTITY_ID'] = $entityId;
		}

		if ($moduleId !== null)
		{
			$field = $this->applyDefaultSettings($field, $moduleId);
		}

		return new Engine\Response\HtmlContent(new SettingsArea($field));
	}

	private function applyDefaultSettings(array $field, ?string $moduleId = null): array
	{
		$moduleId ??= $this->moduleId;
		if (empty($moduleId))
		{
			return $field;
		}

		try
		{
			$defaultSettings = UserFieldAccess::getInstance($moduleId)->getDefaultSettings($field);
		}
		catch (\Throwable)
		{
			return $field;
		}

		if (empty($defaultSettings))
		{
			return $field;
		}

		$field['SETTINGS'] = array_merge($defaultSettings, $field['SETTINGS'] ?? []);

		return $field;
	}

	protected function generateFieldName(): string
	{
		return $this->getFieldPrefix() . time();
	}

	protected function getFieldPrefix(): string
	{
		return 'UF_' . $this->entityId . '_';
	}
}
