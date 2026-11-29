<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

\Bitrix\Main\Loader::includeModule('biconnector');

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\ExternalSource;
use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceRestConnectorTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceRestTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BiConnector\Settings;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Error;
use Bitrix\Main\Errorable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class ExternalConnectionComponent extends CBitrixComponent implements Controllerable, Errorable
{
	use \Bitrix\Main\ErrorableImplementation;

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->errorCollection = new \Bitrix\Main\ErrorCollection();
	}

	public function onPrepareComponentParams($arParams)
	{
		$arParams['CLOSE_AFTER_CREATE'] = $arParams['CLOSE_AFTER_CREATE'] === 'Y' ? 'Y' : 'N';

		return parent::onPrepareComponentParams($arParams);
	}

	public function executeComponent($component = null)
	{
		$checkAccessResult = $this->checkAccess();
		if (!$checkAccessResult->isSuccess())
		{
			$this->arResult['ERROR_MESSAGES'] = $checkAccessResult->getErrorMessages();
			$this->includeComponentTemplate();

			// terminating here cut the page off before the footer, which failed on the top panel
			return;
		}

		$this->arResult['SOURCE_FIELDS'] = [];
		$this->arResult['CAN_MANAGE'] = false;
		$this->arResult['CREATOR_ROLES'] = null;
		if (!$this->arParams['SOURCE_ID'] && SourceAccessService::getInstance()->isEnabled())
		{
			// the roles that will manage the new source, named to the creator before the save
			$this->arResult['CREATOR_ROLES'] = array_values(SourceAccessService::getInstance()->getCreatorRoles());
		}

		if ($this->arParams['SOURCE_ID'])
		{
			$source = ExternalSourceTable::getById((int)$this->arParams['SOURCE_ID'])->fetchObject();
			if ($source)
			{
				$canManage = SourceAccessService::getInstance()->canManage((int)$source->getId());
				$this->arResult['CAN_MANAGE'] = $canManage;

				$this->arResult['SOURCE_FIELDS'] = [
					'id' => $source->getId(),
					'title' => htmlspecialcharsbx($source->getTitle()),
					'type' => $source->getType(),
					'code' => $source->getCode() ?? $source->getType(),
					'active' => $source->getActive(),
				];

				// Connection parameters are disclosed to managers only.
				if ($canManage)
				{
					foreach (ExternalSource\SourceManager::getPublicSettings($source) as $code => $value)
					{
						$this->arResult['SOURCE_FIELDS'][$code] = htmlspecialcharsbx($value);
					}
				}

				if ($source->getType() === Type::Rest->value)
				{
					$isSupportMapping = $this->getConnectorMappingByFilter(['SOURCE_ID' => $source->getId()]);

					$this->arResult['SOURCE_FIELDS']['isSupportMapping'] = $isSupportMapping;
				}
			}
		}
		else
		{
			if (!empty($this->arParams['CONNECTOR_CODE']))
			{
				$this->arResult['SOURCE_FIELDS']['code'] = htmlspecialcharsbx($this->arParams['CONNECTOR_CODE']);
			}

			if (!empty($this->arParams['CONNECTOR_TYPE']))
			{
				$this->arResult['SOURCE_FIELDS']['type'] = htmlspecialcharsbx($this->arParams['CONNECTOR_TYPE']);
				if (
					$this->arParams['CONNECTOR_TYPE'] === Type::Rest->value
					&& $connectorId = ExternalSourceRestConnectorTable::getIdFromCode($this->arParams['CONNECTOR_CODE'] ?? '')
				)
				{
					$isSupportMapping = $this->getConnectorMappingByFilter(['CONNECTOR_ID' => $connectorId]);

					$this->arResult['SOURCE_FIELDS']['isSupportMapping'] = $isSupportMapping;
				}
				elseif (
					$this->arParams['CONNECTOR_TYPE'] === Type::Mysql->value
					|| $this->arParams['CONNECTOR_TYPE'] === Type::Pgsql->value
					|| $this->arParams['CONNECTOR_TYPE'] === Type::Clickhouse->value
				)
				{
					$this->arResult['SOURCE_FIELDS']['code'] = $this->arParams['CONNECTOR_TYPE'];
				}
			}
		}
		$this->arResult['SIGNED_PARAMETERS'] = $this->getSignedParameters();

		$supportedDatabases = ExternalSource\SourceManager::getSupportedDatabases();
		if (!$supportedDatabases)
		{
			$this->arResult['ERROR_MESSAGES'] = ['No databases available'];
			$this->includeComponentTemplate();
			Application::getInstance()->terminate();
		}
		$this->arResult['SUPPORTED_DATABASES'] = $supportedDatabases;
		$this->arResult['FIELDS_CONFIG'] = ExternalSource\SourceManager::getFieldsConfig();
		$this->includeComponentTemplate();
	}

	private function checkAccess(): Result
	{
		$result = new Result();
		if (!Bitrix\BIConnector\Configuration\Feature::isExternalEntitiesEnabled())
		{
			$result->addError(new Error(Loc::getMessage('EXTERNAL_CONNECTION_ERROR_FEATURE')));

			return $result;
		}

		if (!AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_EXTERNAL_DASHBOARD_CONFIG))
		{
			$result->addError(new Error(Loc::getMessage('EXTERNAL_CONNECTION_ERROR_ACCESS')));

			return $result;
		}

		$sourceId = (int)($this->arParams['SOURCE_ID'] ?? 0);
		$accessError = $sourceId > 0 ? SourceAccessGuard::checkUse($sourceId) : SourceAccessGuard::checkAdd();
		if ($accessError)
		{
			$result->addError(new Error($accessError->getMessage()));
		}

		return $result;
	}

	public function configureActions()
	{
		return [];
	}

	/**
	 * @param array $filter
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	protected function getConnectorMappingByFilter(array $filter): bool
	{
		$connector = ExternalSourceRestTable::getList([
			'select' => ['CONNECTOR.SUPPORT_MAPPING'],
			'filter' => $filter,
			'limit' => 1,
		])
			->fetchObject()
			?->getConnector()
		;

		return $connector?->getSupportMapping() ?? false;
	}
}
