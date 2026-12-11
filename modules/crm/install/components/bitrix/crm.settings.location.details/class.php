<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Location\LocationDetailsService;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Error;
use Bitrix\Main\Errorable;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class CrmSettingsLocationDetailsComponent extends CBitrixComponent implements Controllerable, Errorable
{
	private ErrorCollection $errors;

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->errors = new ErrorCollection();
	}

	public function configureActions(): array
	{
		return [
			'save' => [
				'prefilters' => [
					new ActionFilter\Authentication(),
					new ActionFilter\Csrf(),
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\ContentType([ActionFilter\ContentType::JSON]),
				],
			],
		];
	}

	public function getErrors(): array
	{
		return $this->errors->toArray();
	}

	public function getErrorByCode($code): ?Error
	{
		return $this->errors->getErrorByCode($code);
	}

	public function executeComponent(): void
	{
		if (!$this->isAllowed())
		{
			ShowError(Loc::getMessage('CRM_LOCATION_DETAILS_ACCESS_DENIED'));
			return;
		}

		$id = $this->arParams['ID'] ?? null;
		if ($id !== null && (!is_scalar($id) || preg_match('/^[1-9][0-9]*$/D', (string)$id) !== 1))
		{
			ShowError(Loc::getMessage('CRM_LOCATION_DETAILS_NOT_FOUND'));
			return;
		}

		$service = new LocationDetailsService();
		$result = $service->getBootstrap(
			$id === null ? null : (int)$id,
			$this->arParams['PARENT_ID'] ?? null,
			(string)$this->request->getQuery('return_url'),
		);
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				ShowError($error->getMessage());
			}
			return;
		}

		$this->arResult['BOOTSTRAP'] = $result->getData();
		$this->includeComponentTemplate();
	}

	public function saveAction(?int $id = null, array $fields = [], array $names = [], array $external = []): ?array
	{
		if (!$this->isAllowed())
		{
			$this->errors->add([new Error(
				Loc::getMessage('CRM_LOCATION_DETAILS_ACCESS_DENIED'),
				'CRM_LOCATION_ACCESS_DENIED',
			)]);
			return null;
		}

		$result = (new LocationDetailsService())->save($id, $fields, $names, $external);
		if (!$result->isSuccess())
		{
			$this->errors->add($result->getErrors());
			return null;
		}

		return $result->getData();
	}

	private function isAllowed(): bool
	{
		return Container::getInstance()->getUserPermissions()->isCrmAdmin();
	}
}
