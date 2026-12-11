<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\Tax\Panel\Action;

use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Grid\Panel\Action\EditAction as BaseEditAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Result;

final class EditAction extends BaseEditAction
{
	public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
	{
		return null;
	}
}
