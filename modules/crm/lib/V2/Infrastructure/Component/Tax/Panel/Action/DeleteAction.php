<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\Tax\Panel\Action;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Panel\Action\RemoveAction;
use Bitrix\Main\Grid\Panel\Actions;
use Bitrix\Main\Grid\Panel\DefaultValue;
use Bitrix\Main\Grid\Panel\Snippet\Button;
use Bitrix\Main\Grid\Panel\Snippet\Onchange;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class DeleteAction extends RemoveAction
{
	public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
	{
		return null;
	}

	public function getControl(): ?array
	{
		Container::getInstance()->getLocalization()->loadMessages();

		$button = new Button();
		$button->setClass(DefaultValue::REMOVE_BUTTON_CLASS);
		$button->setId(DefaultValue::REMOVE_BUTTON_ID);
		$button->setText((string)Loc::getMessage('CRM_COMMON_ACTION_DELETE'));
		$button->setTitle((string)Loc::getMessage('CRM_COMMON_ACTION_DELETE'));

		$onchange = new Onchange();
		// The grid action panel rewrites callbacks containing "Grid." as its own methods.
		$onchange->addAction([
			'ACTION' => Actions::CALLBACK,
			'DATA' => [['JS' => "BX.Crm.VatGrid['confirmBatchDelete']()"]],
		]);
		$button->setOnchange($onchange);

		return $button->toArray();
	}
}
