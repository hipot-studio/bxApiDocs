<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\DuplicateSearch\Panel;

use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Panel\Action\DataProvider;
use Bitrix\Main\Grid\Panel\Action\ForAllCheckboxAction;
use Bitrix\Main\Grid\Panel\Action\RemoveAction;
use Bitrix\Main\Grid\Panel\Actions;
use Bitrix\Main\Grid\Panel\DefaultValue;
use Bitrix\Main\Grid\Panel\Snippet\Button;
use Bitrix\Main\Grid\Panel\Snippet\Onchange;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Result;

final class Provider extends DataProvider
{
	public function __construct(private readonly string $restoreText)
	{
		parent::__construct();
	}

	public function prepareActions(): array
	{
		return [
			new class($this->restoreText) extends RemoveAction {
				public function __construct(private readonly string $text)
				{
				}

				public function getControl(): ?array
				{
					$button = new Button();
					$button->setClass('ui-btn-link ui-btn-icon-back')
						->setId(DefaultValue::REMOVE_BUTTON_ID)
						->setText($this->text)
						->setTitle($this->text);
					$onchange = new Onchange();
					$onchange->addAction([
						'ACTION' => Actions::CALLBACK,
						'DATA' => [['JS' => 'BX.Event.EventEmitter.emit("CRM:DuplicateSearchExclusions:restoreSelected");']],
					]);
					$button->setOnchange($onchange);

					return $button->toArray();
				}

				public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
				{
					return null;
				}
			},
			new ForAllCheckboxAction(),
		];
	}
}
