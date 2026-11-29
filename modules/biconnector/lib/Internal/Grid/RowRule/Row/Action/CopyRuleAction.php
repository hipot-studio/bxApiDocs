<?php

namespace Bitrix\BIConnector\Internal\Grid\RowRule\Row\Action;

use Bitrix\BIConnector\Superset\Grid\Row\Action\FormatMenuAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class CopyRuleAction extends FormatMenuAction
{
	public static function getId(): ?string
	{
		return 'copy';
	}

	public function getControl(array $rawFields): ?array
	{
		$ruleId = (int)($rawFields['ID'] ?? 0);
		if ($ruleId <= 0)
		{
			return null;
		}

		$this->onclick = RowRuleActionDataProvider::GRID_MANAGER . ".copy({$ruleId})";

		$result = parent::getControl($rawFields);
		$result['html'] = $this->getMenuItem('--o-copy');

		return $result;
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('BICONNECTOR_ROW_RULE_GRID_ACTION_COPY') ?? '';
	}
}
