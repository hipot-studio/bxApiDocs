<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Filter;

use Bitrix\AiAssistant\Grid\McpToken\Provider\McpTokenGridProvider;
use Bitrix\Main\Filter\DataProvider;
use Bitrix\Main\Filter\Settings;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class McpTokenFilterDataProvider extends DataProvider
{
	public function __construct(private readonly string $gridId)
	{
	}

	public function getSettings(): Settings
	{
		return new Settings(['ID' => $this->gridId]);
	}

	public function prepareFields(): array
	{
		$fields = [
			'TITLE' => $this->createField('TITLE', [
				'name' => Loc::getMessage('AIASSISTANT_MCP_TOKEN_FILTER_TITLE'),
				'type' => 'text',
				'default' => true,
			]),
		];
		if (McpTokenGridProvider::isCurrentUserAdmin())
		{
			$fields['USER_ID'] = $this->createField('USER_ID', [
				'name' => Loc::getMessage('AIASSISTANT_MCP_TOKEN_FILTER_USER_ID'),
				'type' => 'entity_selector',
				'default' => true,
				'partial' => true,
			]);
		}

		return $fields;
	}

	public function prepareFieldData($fieldID): ?array
	{
		if ($fieldID !== 'USER_ID' || !McpTokenGridProvider::isCurrentUserAdmin())
		{
			return null;
		}

		return [
			'params' => [
				'multiple' => 'N',
				'dialogOptions' => [
					'context' => 'AIASSISTANT_MCP_TOKEN_FILTER',
					'entities' => [['id' => 'user']],
				],
			],
		];
	}

	public function prepareFilterValue(array $rawFilterValue): array
	{
		$filter = [];
		$title = $rawFilterValue['TITLE'] ?? '';
		if (!is_string($title) || trim($title) === '')
		{
			$title = $rawFilterValue['FIND'] ?? '';
		}
		if (is_string($title) && trim($title) !== '')
		{
			$filter['TITLE'] = trim($title);
		}
		if (McpTokenGridProvider::isCurrentUserAdmin() && isset($rawFilterValue['USER_ID']))
		{
			$filter['USER_ID'] = $rawFilterValue['USER_ID'];
		}

		return $filter;
	}
}
