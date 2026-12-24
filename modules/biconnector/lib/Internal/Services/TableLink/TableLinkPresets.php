<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Entity\TableLink;

/**
 * The links that the module installs itself, in batches. Batches are installed in the order of the list, each once:
 * a released batch is never changed, new links go to a new batch.
 *
 * A batch may also carry templates: links whose tables carry the identifier of an entity of the portal, such as the
 * product rows of a smart process. The installer expands a template by the entities that exist when the batch is
 * installed; an entity created later gets its link from the handler of its creation.
 */
final class TableLinkPresets
{
	public const BATCH_INITIAL = 'initial';
	public const BATCH_CRM_RELATIONS = 'crm_relations';

	public const TEMPLATE_SMART_PROCESS = 'smart_process';

	private const KEY = 'ID';

	private const SMART_PROCESS_ITEMS_PREFIX = 'crm_dynamic_items_';
	private const SMART_PROCESS_PRODUCTS_PREFIX = 'crm_dynamic_items_prod_';
	private const SMART_PROCESS_PRODUCT_FIELD = 'ITEM_ID';

	/**
	 * @return array<string, list<array{
	 *     tableCode: string,
	 *     fieldCode: string,
	 *     parentTableCode: string,
	 *     parentFieldCode: string,
	 * }>>
	 */
	public static function getBatches(): array
	{
		return [
			self::BATCH_INITIAL => [
				self::link('crm_deal_uf', 'DEAL_ID', 'crm_deal'),
				self::link('crm_deal_product_row', 'DEAL_ID', 'crm_deal'),
				self::link('crm_deal_stage_history', 'DEAL_ID', 'crm_deal'),
				self::link('crm_lead_uf', 'LEAD_ID', 'crm_lead'),
				self::link('crm_lead_status_history', 'LEAD_ID', 'crm_lead'),
				self::link('crm_lead_product_row', 'LEAD_ID', 'crm_lead'),
				self::link('crm_company_uf', 'COMPANY_ID', 'crm_company'),
				self::link('crm_contact_uf', 'CONTACT_ID', 'crm_contact'),
				self::link('task_uf', 'TASK_ID', 'task'),
				self::link('task_elapsed_time', 'TASK_ID', 'task'),
				self::link('task_result', 'TASK_ID', 'task'),
				self::link('task_history', 'TASK_ID', 'task'),
				self::link('task_efficiency', 'TASK_ID', 'task'),
			],
			self::BATCH_CRM_RELATIONS => [
				self::link('crm_deal_contact', 'DEAL_ID', 'crm_deal'),
				self::link('crm_lead_contact', 'LEAD_ID', 'crm_lead'),
				self::link('crm_contact_company', 'CONTACT_ID', 'crm_contact'),
				self::link('crm_quote_uf', 'QUOTE_ID', 'crm_quote'),
				self::link('crm_quote_product_row', 'QUOTE_ID', 'crm_quote'),
				self::link('crm_quote_contact', 'QUOTE_ID', 'crm_quote'),
			],
		];
	}

	/**
	 * @return array<string, string[]> The templates of each batch that has them, by the code of the batch.
	 */
	public static function getTemplates(): array
	{
		return [
			self::BATCH_CRM_RELATIONS => [self::TEMPLATE_SMART_PROCESS],
		];
	}

	/**
	 * The link of the product rows of a smart process to its items, in the shape of a preset.
	 *
	 * @param int $entityTypeId Entity type id of the smart process.
	 */
	public static function buildSmartProcessLink(int $entityTypeId): array
	{
		return self::link(
			self::SMART_PROCESS_PRODUCTS_PREFIX . $entityTypeId,
			self::SMART_PROCESS_PRODUCT_FIELD,
			self::SMART_PROCESS_ITEMS_PREFIX . $entityTypeId,
		);
	}

	/**
	 * A default link is the one the module wrote and nobody has touched since: no author, and the same tables and
	 * fields as a preset of any batch or as the link of a smart process.
	 *
	 * @param array|null $batches In the shape of getBatches(), which is the default.
	 */
	public static function isDefaultLink(TableLink $link, ?array $batches = null): bool
	{
		if ($link->getCreatedById() > 0 || $link->getUpdatedById() > 0)
		{
			return false;
		}

		$preset = self::findPreset($link->getTableCode(), $batches ?? self::getBatches())
			?? self::findSmartProcessPreset($link->getTableCode())
		;

		return $preset !== null
			&& $preset['fieldCode'] === $link->getFieldCode()
			&& $preset['parentTableCode'] === $link->getParentTableCode()
			&& $preset['parentFieldCode'] === $link->getParentFieldCode()
		;
	}

	/**
	 * @param array|null $batches In the shape of getBatches(), which is the default.
	 *
	 * @return bool Whether the table has a preset of any batch or is the product rows of a smart process.
	 */
	public static function isPresetTable(string $tableCode, ?array $batches = null): bool
	{
		return self::findPreset($tableCode, $batches ?? self::getBatches()) !== null
			|| self::findSmartProcessPreset($tableCode) !== null
		;
	}

	private static function findPreset(string $tableCode, array $batches): ?array
	{
		foreach ($batches as $presets)
		{
			foreach ($presets as $preset)
			{
				if ($preset['tableCode'] === $tableCode)
				{
					return $preset;
				}
			}
		}

		return null;
	}

	private static function findSmartProcessPreset(string $tableCode): ?array
	{
		if (!str_starts_with($tableCode, self::SMART_PROCESS_PRODUCTS_PREFIX))
		{
			return null;
		}

		$entityTypeId = substr($tableCode, strlen(self::SMART_PROCESS_PRODUCTS_PREFIX));

		return preg_match('/^[1-9]\d*$/', $entityTypeId) ? self::buildSmartProcessLink((int)$entityTypeId) : null;
	}

	private static function link(string $tableCode, string $fieldCode, string $parentTableCode): array
	{
		return [
			'tableCode' => $tableCode,
			'fieldCode' => $fieldCode,
			'parentTableCode' => $parentTableCode,
			'parentFieldCode' => self::KEY,
		];
	}
}
