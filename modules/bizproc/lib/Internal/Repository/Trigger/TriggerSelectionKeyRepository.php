<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Trigger;

use Bitrix\Bizproc\Internal\Entity\Trigger\TriggerSelectionKey;
use Bitrix\Bizproc\Internal\Entity\Trigger\TriggerSelectionKeyCollection;
use Bitrix\Bizproc\Internal\Model\Trigger\WorkflowTemplateTriggerKeyTable;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;

class TriggerSelectionKeyRepository
{
	/**
	 * Leaves exactly the given keys stored for the template.
	 *
	 * @throws PersistenceException
	 */
	public function syncForTemplate(int $templateId, TriggerSelectionKeyCollection $keys): void
	{
		$filter = Query::filter()->where('TEMPLATE_ID', $templateId);
		$triggerNames = array_map(
			static fn(TriggerSelectionKey $key): string => $key->getTriggerName(),
			$keys->getCollectionItems(),
		);
		if ($triggerNames)
		{
			$filter->whereNotIn('TRIGGER_NAME', $triggerNames);
		}
		WorkflowTemplateTriggerKeyTable::deleteByFilter($filter);

		if ($keys->isEmpty())
		{
			return;
		}

		$result = WorkflowTemplateTriggerKeyTable::addMergeMulti($keys->toArray(), true);
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Unable to save trigger selection keys: ' . implode('; ', $result->getErrorMessages())
			);
		}
	}

	public function deleteForTemplate(int $templateId): void
	{
		WorkflowTemplateTriggerKeyTable::deleteByFilter(Query::filter()->where('TEMPLATE_ID', $templateId));
	}
}
