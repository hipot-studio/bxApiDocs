<?php

namespace Bitrix\BIConnector\Internal\Grid\RowRule\Row\Action;

use Bitrix\BIConnector\Superset\Grid\Row\Action\FormatMenuAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class DeleteRuleAction extends FormatMenuAction
{
	public static function getId(): ?string
	{
		return 'delete';
	}

	public function getControl(array $rawFields): ?array
	{
		$ruleId = (int)($rawFields['ID'] ?? 0);
		// a used rule is deleted only by those who set up the rights on tables
		if ($ruleId <= 0 || !empty($rawFields['IS_READ_ONLY']))
		{
			return null;
		}

		$this->onclick = RowRuleActionDataProvider::GRID_MANAGER . ".remove({$ruleId})";

		$result = parent::getControl($rawFields);
		$result['html'] = $this->getMenuItem('--o-trashcan', true);

		return $result;
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('BICONNECTOR_ROW_RULE_GRID_ACTION_DELETE') ?? '';
	}
}
