<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Panel;

use Bitrix\Main\Grid\Panel\Action\DataProvider;
use Bitrix\Main\Grid\Panel\Action\EditAction;
use Bitrix\Main\Grid\Panel\Action\ForAllCheckboxAction;
use Bitrix\Main\Grid\Panel\Action\RemoveAction;
use Bitrix\Main\Grid\Panel\Actions;
use Bitrix\Main\Grid\Panel\DefaultValue;
use Bitrix\Main\Grid\Panel\Snippet\Button;
use Bitrix\Main\Grid\Panel\Snippet\Onchange;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Result;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Web\Json;
use Closure;

final class Provider extends DataProvider
{
	public function __construct(
		private readonly string $deleteText,
		private readonly string $editText,
		private readonly Closure $getScopeData,
	)
	{
		parent::__construct();
	}

	public function prepareControls(): array
	{
		[$scopeCount, $filter] = ($this->getScopeData)();
		$controls = parent::prepareControls();
		$controls[] = [
			'TYPE' => 'CUSTOM',
			'ID' => 'crm-product-property-grid-scope-data',
			'VALUE' => '<span hidden data-role="crm-product-property-grid-scope"'
				. ' data-scope-count="' . $scopeCount . '"'
				. ' data-filter="' . HtmlFilter::encode(Json::encode($filter)) . '"></span>',
		];

		return $controls;
	}

	public function prepareActions(): array
	{
		return [
			new class($this->editText) extends EditAction {
				public function __construct(private readonly string $text)
				{
				}

				public function getControl(): ?array
				{
					$editButton = parent::getControl();
					$editButton['TEXT'] = $this->text;
					$editButton['TITLE'] = $this->text;
					foreach ($editButton['ONCHANGE'] as &$action)
					{
						if ($action['ACTION'] !== Actions::CREATE)
						{
							continue;
						}
						foreach ($action['DATA'] as &$button)
						{
							if ($button['ID'] !== DefaultValue::SAVE_BUTTON_ID)
							{
								continue;
							}
							$button['ONCHANGE'] = [[
								'ACTION' => Actions::CALLBACK,
								'DATA' => [[
									'JS' => 'BX.Event.EventEmitter.emit("CRM:ProductPropertyGrid:editSelected");',
								]],
							]];
						}
						unset($button);
					}
					unset($action);

					return $editButton;
				}

				public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
				{
					return null;
				}
			},
			new class($this->deleteText) extends RemoveAction {
				public function __construct(private readonly string $text)
				{
				}

				public function getControl(): ?array
				{
					$button = new Button();
					$button->setClass(DefaultValue::REMOVE_BUTTON_CLASS)
						->setId(DefaultValue::REMOVE_BUTTON_ID)
						->setText($this->text)
						->setTitle($this->text)
					;
					$onchange = new Onchange();
					$onchange->addAction([
						'ACTION' => Actions::CALLBACK,
						'DATA' => [[
							'JS' => 'BX.Event.EventEmitter.emit("CRM:ProductPropertyGrid:deleteSelected");',
						]],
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
