<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\RequisitePreset\Grid\Panel\Action;

use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Panel\Action\DataProvider;
use Bitrix\Main\Grid\Panel\Action\EditAction;
use Bitrix\Main\Grid\Panel\Action\ForAllCheckboxAction;
use Bitrix\Main\Grid\Panel\Action\RemoveAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Result;

final class PresetDataProvider extends DataProvider
{
	public function __construct(\Bitrix\Main\Grid\Settings $settings, private readonly bool $canEditInline)
	{
		parent::__construct($settings);
	}

	public function prepareActions(): array
	{
		$gridId = \Bitrix\Main\Web\Json::encode($this->getSettings()->getId());
		$actions = [];
		if ($this->canEditInline)
		{
			$actions[] = new class($gridId) extends EditAction {
				public function __construct(private readonly string $gridId)
				{
				}

				public function getControl(): ?array
				{
					$control = parent::getControl();
					$replace = function(array &$node) use (&$replace): void {
						foreach ($node as &$value)
						{
							if (is_array($value))
							{
								$replace($value);
							}
							elseif (is_string($value))
							{
								$method = match ($value) {
									'Grid.editSelectedSave()' => 'saveSelected()',
									'Grid.editSelectedCancel()' => 'cancelEdit()',
									'Grid.editSelected()' => 'startEdit()',
									default => null,
								};
								if ($method !== null)
								{
									$value = 'BX.Crm.RequisitePresetList.get(' . $this->gridId . ').' . $method;
								}
							}
						}
						unset($value);
					};
					$replace($control);

					return $control;
				}

				public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
				{
					return null;
				}
			};
		}
		$actions[] = new class($gridId) extends RemoveAction {
			public function __construct(private readonly string $gridId)
			{
			}

			public function getControl(): ?array
			{
				$control = parent::getControl();
				foreach ($control['ONCHANGE'] as &$change)
				{
					unset(
						$change['CONFIRM'],
						$change['CONFIRM_MESSAGE'],
						$change['CONFIRM_APPLY_BUTTON'],
						$change['CONFIRM_CANCEL_BUTTON'],
					);
					foreach ($change['DATA'] as &$item)
					{
						if (($item['JS'] ?? null) === 'Grid.removeSelected()')
						{
							$item['JS'] = 'BX.Crm.RequisitePresetList.get(' . $this->gridId . ').deleteSelected()';
						}
					}
					unset($item);
				}
				unset($change);

				return $control;
			}

			public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
			{
				return null;
			}
		};
		$actions[] = new ForAllCheckboxAction();

		return $actions;
	}
}
