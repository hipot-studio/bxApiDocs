<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

/**
 * The links that the module installs itself, in batches. Batches are installed in the order of the list, each once:
 * a released batch is never changed, new links go to a new batch.
 */
final class TableLinkPresets
{
	public const BATCH_INITIAL = 'initial';

	private const KEY = 'ID';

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
		];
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
