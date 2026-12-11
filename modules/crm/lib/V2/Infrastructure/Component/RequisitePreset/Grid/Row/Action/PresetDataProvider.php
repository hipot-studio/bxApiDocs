<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\RequisitePreset\Grid\Row\Action;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Grid\Row\Action\BaseAction;
use Bitrix\Main\Grid\Row\Action\DataProvider;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class PresetDataProvider extends DataProvider
{
	public function prepareActions(): array
	{
		$actions = [];
		foreach (['edit', 'fields', 'defaultCompany', 'defaultContact'] as $actionId)
		{
			$actions[] = new class($actionId, $this->getSettings()->getId()) extends BaseAction {
				public function __construct(private readonly string $actionId, private readonly string $gridId)
				{
				}

				public static function getId(): ?string
				{
					return null;
				}

				public function processRequest(HttpRequest $request): ?Result
				{
					return null;
				}

				protected function getText(): string
				{
					return (string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_ACTION_' . strtoupper($this->actionId));
				}

				public function getControl(array $rawFields): ?array
				{
					$id = (int)($rawFields['ID'] ?? 0);
					if ($id <= 0)
					{
						return null;
					}
					if (str_starts_with($this->actionId, 'default') && (
						$rawFields['REQUISITE_DEF_FOR_COMPANY'] === 'Y'
						|| $rawFields['REQUISITE_DEF_FOR_CONTACT'] === 'Y'
					))
					{
						return null;
					}
					if ($this->actionId === 'fields')
					{
						$url = Container::getInstance()->getRouter()->getRequisitePresetFieldsUrl($id);
						if ($url === null)
						{
							return null;
						}

						$this->href = $url->getUri();

						return parent::getControl($rawFields);
					}
					$method = match ($this->actionId) {
						'defaultCompany', 'defaultContact' => 'setDefault',
						default => 'edit',
					};
					$arguments = (string)$id;
					if ($this->actionId === 'defaultCompany' || $this->actionId === 'defaultContact')
					{
						$arguments .= ", '" . ($this->actionId === 'defaultCompany' ? 'company' : 'contact') . "'";
					}
					$this->onclick = 'BX.Crm.RequisitePresetList.get(' . Json::encode($this->gridId)
						. ').' . $method . '(' . $arguments . '); return false;';
					$this->default = $this->actionId === 'edit';

					return parent::getControl($rawFields);
				}
			};
		}

		return $actions;
	}
}
