<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Filter;

use Bitrix\Main\Filter\DataProvider;
use Bitrix\Main\Filter\Settings;
use Bitrix\Main\Localization\Loc;

/**
 * Filter data provider for MCP server grid
 */
class McpServerFilterDataProvider extends DataProvider
{
	private string $gridId;

	public function __construct(string $gridId)
	{
		$this->gridId = $gridId;
	}

	/**
	 * Get filter settings
	 */
	public function getSettings(): Settings
	{
		return new Settings([
			'ID' => $this->gridId,
		]);
	}

	/**
	 * Prepare filter fields
	 */
	public function prepareFields(): array
	{
		$result = [];
		
		// Name filter field (for advanced search in filter form)
		$result['NAME'] = $this->createField('NAME', [
			'name' => Loc::getMessage('AIASSISTANT_MCP_SERVER_FILTER_FIELD_NAME'),
			'type' => 'text',
			'default' => true,
			'partial' => true,
		]);

		// Active status field
		// Disabled for now
//		$result['IS_ACTIVE'] = $this->createField('IS_ACTIVE', [
//			'name' => Loc::getMessage('AIASSISTANT_MCP_SERVER_FILTER_FIELD_IS_ACTIVE'),
//			'type' => 'checkbox',
//			'default' => false,
//		]);

		return $result;
	}

	/**
	 * Prepare additional data for specific filter field
	 */
	public function prepareFieldData($fieldID): ?array
	{
		// Return null for all fields as we don't need additional data
		// This can be extended later if needed (e.g., for entity_selector fields)
		return null;
	}
	
	/**
	 * Prepare ui filter value to be suitable for corresponding entity getList
	 * Convert FIND field to NAME search
	 */
	public function prepareFilterValue(array $rawFilterValue): array
	{
		// Handle quick search FIND field
		if (!empty($rawFilterValue['FIND']))
		{
			// Convert FIND to NAME search if NAME is not already set
			if (!isset($rawFilterValue['NAME']))
			{
				$rawFilterValue['NAME'] = $rawFilterValue['FIND'];
			}
		}
		
		return $rawFilterValue;
	}
}

