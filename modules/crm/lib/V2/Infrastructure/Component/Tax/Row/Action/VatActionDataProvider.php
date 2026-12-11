<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\Tax\Row\Action;

use Bitrix\Main\Grid\Row\Action\DataProvider;

final class VatActionDataProvider extends DataProvider
{
	public function prepareActions(): array
	{
		return [new EditAction(), new DeleteAction()];
	}
}
