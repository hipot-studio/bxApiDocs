<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\RequisitePreset;

use Bitrix\Crm\EntityPreset;
use Bitrix\Crm\EntityRequisite;
use Bitrix\Crm\Service\Container;
use Bitrix\Main;

Main\Localization\Loc::loadMessages(__FILE__);

final class PresetProvider
{
	private ?array $defaultPresetIds = null;

	public function __construct(private readonly int $userId, private readonly ?EntityPreset $preset = null)
	{
	}

	public function getEditorData(?int $id = null): Main\Result
	{
		$result = $this->checkAccess();
		if (!$result->isSuccess())
		{
			return $result;
		}

		$preset = null;
		if ($id !== null)
		{
			$row = $this->getPreset()->getById($id);
			if (!is_array($row) || (int)$row['ENTITY_TYPE_ID'] !== EntityPreset::Requisite)
			{
				return $result->addError(new Main\Error('', 'PRESET_NOT_FOUND'));
			}
			$preset = [
				'id' => (int)$row['ID'],
				'name' => (string)$row['NAME'],
				'active' => (string)$row['ACTIVE'],
				'sort' => (int)$row['SORT'],
				'countryId' => (int)$row['COUNTRY_ID'],
			];
		}

		$groups = [];
		$countries = EntityPreset::getCountryList();
		$countryMessages = null;
		foreach (EntityRequisite::getFixedPresetList() as $sample)
		{
			$countryId = (int)$sample['COUNTRY_ID'];
			if (!isset($groups[$countryId]))
			{
				$countryTitle = (string)($countries[$countryId] ?? '');
				if ($countryTitle === '')
				{
					$countryMessages ??= Main\Localization\Loc::loadLanguageFile(
						$_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/tools.php',
						LANGUAGE_ID,
					);
					$countryTitle = (string)($countryMessages['COUNTRY_' . $countryId] ?? $countryId);
				}
				$groups[$countryId] = [
					'countryId' => $countryId,
					'title' => $countryTitle,
					'items' => [],
				];
			}
			$groups[$countryId]['items'][] = ['id' => (int)$sample['ID'], 'title' => (string)$sample['NAME']];
		}
		$currentCountryId = EntityPreset::getCurrentCountryId();
		$ordered = [];
		if (isset($groups[$currentCountryId]))
		{
			$ordered[] = $groups[$currentCountryId];
			unset($groups[$currentCountryId]);
		}

		return $result->setData([
			'preset' => $preset,
			'defaults' => ['name' => '', 'active' => 'Y', 'sort' => 500, 'countryId' => $currentCountryId],
			'sampleGroups' => array_merge($ordered, array_values($groups)),
		]);
	}

	public function getPage(array $order, int $offset, int $limit): Main\Result
	{
		$result = $this->checkAccess();
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($offset < 0 || $limit < 1 || $limit > 500
			|| array_diff(array_keys($order), ['ID', 'NAME', 'ACTIVE', 'SORT', 'COUNTRY_ID']) !== []
			|| array_diff(array_values($order), ['ASC', 'DESC']) !== [])
		{
			return $result->addError(new Main\Error('', 'INVALID_ARGUMENT'));
		}
		$order = $order === [] ? ['SORT' => 'ASC', 'ID' => 'ASC'] : $order;
		$order['ID'] ??= 'ASC';
		$defaults = $this->getDefaultPresetIds();
		$rows = [];
		$cursor = $this->getPreset()->getList([
			'filter' => ['=ENTITY_TYPE_ID' => EntityPreset::Requisite],
			'order' => $order,
			'offset' => $offset,
			'limit' => $limit,
			'select' => ['ID', 'NAME', 'ACTIVE', 'SORT', 'COUNTRY_ID'],
		]);
		while ($row = $cursor->fetch())
		{
			$row['ID'] = (int)$row['ID'];
			$row['SORT'] = (int)$row['SORT'];
			$row['COUNTRY_ID'] = (int)$row['COUNTRY_ID'];
			$row['REQUISITE_DEF_FOR_COMPANY'] = $row['ID'] === $defaults['companyPresetId'] ? 'Y' : 'N';
			$row['REQUISITE_DEF_FOR_CONTACT'] = $row['ID'] === $defaults['contactPresetId'] ? 'Y' : 'N';
			$rows[] = $row;
		}

		return $result->setData(['rows' => $rows]);
	}

	public function getCount(): Main\Result
	{
		$result = $this->checkAccess();

		return $result->isSuccess()
			? $result->setData(['count' => (int)$this->getPreset()->getCountByFilter([
				'=ENTITY_TYPE_ID' => EntityPreset::Requisite,
			])])
			: $result;
	}

	public function getListContext(): Main\Result
	{
		$result = $this->checkAccess();
		if (!$result->isSuccess())
		{
			return $result;
		}
		$notice = null;
		if ($this->getPreset()->checkNeedChangeCurrentCountry())
		{
			$sourceId = EntityPreset::getCurrentCountryId();
			$targetId = (int)Main\Config\Option::get('crm', '~crm_requisite_current_country_can_change', 0);
			$countries = EntityPreset::getCountryList();
			$sourceName = (string)($countries[$sourceId] ?? '');
			$targetName = (string)($countries[$targetId] ?? '');
			$notice = [
				'sourceCountryId' => $sourceId,
				'targetCountryId' => $targetId,
				'sourceCountryName' => $sourceName,
				'targetCountryName' => $targetName,
				'title' => (string)Main\Localization\Loc::getMessage(
					'CRM_PRESET_LIST_CHANGE_CURRENT_COUNTRY_MSG_TITLE',
					['#DST_COUNTRY_NAME#' => $targetName],
				),
				'text' => (string)Main\Localization\Loc::getMessage(
					'CRM_PRESET_LIST_CHANGE_CURRENT_COUNTRY_MSG_TEXT',
					['#SRC_COUNTRY_NAME#' => $sourceName, '#DST_COUNTRY_NAME#' => $targetName],
				),
				'acceptText' => (string)Main\Localization\Loc::getMessage(
					'CRM_PRESET_LIST_CHANGE_CURRENT_COUNTRY_MSG_TEXT_OK'
				),
				'rejectText' => (string)Main\Localization\Loc::getMessage(
					'CRM_PRESET_LIST_CHANGE_CURRENT_COUNTRY_MSG_TEXT_CANCEL'
				),
				'hideText' => (string)Main\Localization\Loc::getMessage(
					'CRM_PRESET_LIST_CHANGE_CURRENT_COUNTRY_MSG_HIDE_TEXT'
				),
			];
		}

		return $result->setData($this->getDefaultPresetIds() + ['countryNotice' => $notice]);
	}

	private function getDefaultPresetIds(): array
	{
		return $this->defaultPresetIds ??= [
			'companyPresetId' => (int)EntityRequisite::getDefaultPresetId(\CCrmOwnerType::Company),
			'contactPresetId' => (int)EntityRequisite::getDefaultPresetId(\CCrmOwnerType::Contact),
		];
	}

	private function checkAccess(): Main\Result
	{
		$result = new Main\Result();
		if ($this->userId <= 0 || $this->userId !== (int)Container::getInstance()->getContext()->getUserId()
			|| !Container::getInstance()->getUserPermissions($this->userId)->isCrmAdmin())
		{
			$result->addError(new Main\Error('', 'ACCESS_DENIED'));
		}

		return $result;
	}

	private function getPreset(): EntityPreset
	{
		return $this->preset ?? EntityPreset::getSingleInstance();
	}
}
