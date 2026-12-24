<?php

namespace Bitrix\Bizproc\Integration\Crm;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Crm\StatusTable;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Sale\OrderStatus;

final class StageEventListener
{
	private static array $deletedStages = [];

	public static function onDelete(Event $event): void
	{
		$module = $event->getModuleId();
		$id = $event->getParameter('id')['ID'];
		unset(self::$deletedStages[$module][$id]);

		if ($module === 'sale')
		{
			$orderStatus = OrderStatus::getList([
				'select' => ['ID'],
				'filter' => ['=ID' => $id],
			])->fetch();
			if (!$orderStatus || !Loader::includeModule('crm'))
			{
				return;
			}

			$entityTypeId = \CCrmOwnerType::Order;
			$statusId = $id;
		}
		else
		{
			$row = StatusTable::getById($id)->fetch();
			if (!$row)
			{
				return;
			}

			$entityTypeId = self::resolveEntityTypeId($row['ENTITY_ID']);
			$statusId = $row['STATUS_ID'];
		}

		$documentType = \CCrmBizProcHelper::ResolveDocumentType($entityTypeId);
		if ($documentType !== null && $statusId !== '')
		{
			self::$deletedStages[$module][$id] = [$documentType, $statusId];
		}
	}

	public static function onAfterDelete(Event $event): void
	{
		$module = $event->getModuleId();
		$id = $event->getParameter('id')['ID'];
		$stage = self::$deletedStages[$module][$id] ?? null;
		unset(self::$deletedStages[$module][$id]);
		if ($stage === null)
		{
			return;
		}

		[[$documentModule, $entity, $documentType], $statusId] = $stage;
		$templates = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('MODULE_ID', $documentModule)
			->where('ENTITY', $entity)
			->where('DOCUMENT_TYPE', $documentType)
			->where('DOCUMENT_STATUS', $statusId)
			->where('AUTO_EXECUTE', \CBPDocumentEventType::Automation)
			->exec()
		;

		while ($template = $templates->fetch())
		{
			try
			{
				\CBPWorkflowTemplateLoader::delete($template['ID']);
			}
			catch (\CBPInvalidOperationException)
			{
				// Bizproc requires the template while its workflows exist.
			}
		}
	}

	private static function resolveEntityTypeId(string $stageEntityId): int
	{
		// Deal stages can outlive their category during category deletion.
		if (preg_match('/^(.+)_STAGE(?:_\d+)?$/D', $stageEntityId, $matches))
		{
			return \CCrmOwnerType::ResolveID($matches[1]);
		}

		if ($stageEntityId === 'INVOICE_STATUS')
		{
			return \CCrmOwnerType::Invoice;
		}

		return (int)(\CCrmStatus::GetEntityTypes()[$stageEntityId]['ENTITY_TYPE_ID'] ?? 0);
	}
}
