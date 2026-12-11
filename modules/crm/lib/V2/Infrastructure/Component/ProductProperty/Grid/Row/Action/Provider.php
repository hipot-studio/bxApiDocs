<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Row\Action;

use Bitrix\Main\Grid\Row\Action\DataProvider;
use Bitrix\Main\Web\Json;

final class Provider extends DataProvider
{
	public function __construct(
		private readonly string $editUrlTemplate,
		private readonly string $editText,
		private readonly string $deleteText,
	)
	{
		parent::__construct();
	}

	public function prepareActions(): array
	{
		return [];
	}

	public function prepareControls(array $rawFields): array
	{
		$id = (int)($rawFields['ID'] ?? 0);
		if ($id <= 0)
		{
			return [];
		}
		$url = str_replace('#prop_id#', (string)$id, $this->editUrlTemplate);
		$scheme = parse_url($url, PHP_URL_SCHEME);
		if ($scheme === false || ($scheme !== null && !in_array(strtolower($scheme), ['http', 'https'], true)))
		{
			return [];
		}

		return [
			['TEXT' => $this->editText, 'HREF' => $url],
			['TEXT' => $this->deleteText,
				'ONCLICK' => 'BX.Event.EventEmitter.emit("CRM:ProductPropertyGrid:deleteRow", '
					. Json::encode(['id' => $id]) . ');'],
		];
	}
}
