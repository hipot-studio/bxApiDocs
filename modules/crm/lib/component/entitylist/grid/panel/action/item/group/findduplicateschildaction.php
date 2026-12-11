<?php

namespace Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\Group;

use Bitrix\Crm\Component\EntityList\Grid\Panel\Event;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Panel\Action\Group\GroupChildAction;
use Bitrix\Main\Grid\Panel\Actions;
use Bitrix\Main\Grid\Panel\DefaultValue;
use Bitrix\Main\Grid\Panel\Snippet;
use Bitrix\Main\Grid\Panel\Snippet\Onchange;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class FindDuplicatesChildAction extends GroupChildAction
{
	public function __construct(
		private int $entityTypeId,
		private string $gridId,
	)
	{
	}

	public static function getId(): string
	{
		return 'find_duplicates';
	}

	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_GRID_PANEL_GROUP_ACTION_FIND_DUPLICATES');
	}

	public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
	{
		return null;
	}

	protected function getOnchange(): Onchange
	{
		$onchange = new Onchange();
		$onchange->addAction([
			'ACTION' => Actions::SHOW,
			'DATA' => [['ID' => DefaultValue::FOR_ALL_CHECKBOX_ID]],
		]);

		$callback = (new Event('openDuplicateSearch'))
			->addEntityTypeId($this->entityTypeId)
			->addGridId($this->gridId)
			->buildJsCallback();

		$onchange->addAction([
			'ACTION' => Actions::CREATE,
			'DATA' => [
				(new Snippet())->getApplyButton([
					'ONCHANGE' => [[
						'ACTION' => Actions::CALLBACK,
						'DATA' => [['JS' => $callback]],
					]],
				]),
			],
		]);

		return $onchange;
	}
}
