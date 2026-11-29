<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Grid\Options as GridOptions;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\HandOut\ResultService;

Loc::loadMessages(__FILE__);

CBitrixComponent::includeComponentClass('bitrix:sign.base');

final class SignHandOutResultComponent extends SignBaseComponent
{
	private const DEFAULT_GRID_ID = 'SIGN_HAND_OUT_RESULT_GRID';
	private const DEFAULT_PAGE_SIZE = 20;
	private const MAX_PAGE_SIZE = 200;

	private ResultService $resultService;

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->resultService = Container::instance()->getHandOutResultService();
	}

	public function exec(): void
	{
		$operationId = $this->getIntParam('OPERATION_ID');
		$gridId = $this->getStringParam('GRID_ID') ?: self::DEFAULT_GRID_ID;
		$navigation = $this->getNavigation($gridId);
		$result = $this->resultService->getForOwner(
			$operationId,
			(int)CurrentUser::get()->getId(),
			$navigation->getCurrentPage(),
			$navigation->getPageSize(),
		);

		if (!$result->isSuccess())
		{
			$this->setResult('ERROR_CODE', (string)$result->getErrors()[0]->getCode());

			return;
		}

		$data = $result->getData();
		$navigation->setRecordCount((int)($data['totalCount'] ?? 0));

		$this->setParam('GRID_ID', $gridId);
		$this->setParam('COLUMNS', $this->getGridColumns());
		$this->setResult('OPERATION', is_array($data['operation'] ?? null) ? $data['operation'] : []);
		$this->setResult('ITEMS', is_array($data['items'] ?? null) ? $data['items'] : []);
		$this->setResult('PAGE_NAVIGATION', $navigation);
		$this->setResult('TOTAL_COUNT', (int)($data['totalCount'] ?? 0));
	}

	private function getNavigation(string $gridId): PageNavigation
	{
		if (($this->arResult['PAGE_NAVIGATION'] ?? null) instanceof PageNavigation)
		{
			return $this->arResult['PAGE_NAVIGATION'];
		}

		$navigationOptions = (new GridOptions($gridId))->getNavParams([
			'nPageSize' => self::DEFAULT_PAGE_SIZE,
		]);
		$pageSize = max(
			1,
			min(self::MAX_PAGE_SIZE, (int)($navigationOptions['nPageSize'] ?? self::DEFAULT_PAGE_SIZE)),
		);
		$navigation = (new PageNavigation($gridId))
			->allowAllRecords(false)
			->setPageSize($pageSize)
		;
		$navigation->initFromUri();
		$this->setResult('PAGE_NAVIGATION', $navigation);

		return $navigation;
	}

	private function getGridColumns(): array
	{
		return [
			[
				'id' => 'EMPLOYEE',
				'name' => Loc::getMessage('SIGN_HAND_OUT_RESULT_COLUMN_EMPLOYEE'),
				'default' => true,
			],
			[
				'id' => 'RESULT',
				'name' => Loc::getMessage('SIGN_HAND_OUT_RESULT_COLUMN_RESULT'),
				'default' => true,
			],
			[
				'id' => 'FAILURE_REASON',
				'name' => Loc::getMessage('SIGN_HAND_OUT_RESULT_COLUMN_FAILURE_REASON'),
				'default' => true,
			],
			[
				'id' => 'DATE_ISSUED',
				'name' => Loc::getMessage('SIGN_HAND_OUT_RESULT_COLUMN_DATE_ISSUED'),
				'default' => true,
			],
			[
				'id' => 'DOWNLOAD',
				'name' => Loc::getMessage('SIGN_HAND_OUT_RESULT_COLUMN_DOWNLOAD'),
				'default' => true,
			],
		];
	}
}
