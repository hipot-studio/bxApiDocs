<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Result;

final class AgentOwnedMetadataService
{
	/**
	 * @param list<string> $fieldsToRelease
	 * @param null|callable(): Result $beforeWrite
	 */
	public function release(int $templateId, array $fieldsToRelease, ?callable $beforeWrite = null): Result
	{
		$result = new Result();
		$fields = AgentOwnedMetadata::onlyKnownFields($fieldsToRelease);
		if ($templateId <= 0 || $fields === [])
		{
			return $result;
		}

		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		if ($draft === null)
		{
			return $result;
		}

		$templateData = is_array($draft['TEMPLATE_DATA']) ? $draft['TEMPLATE_DATA'] : [];
		$nextTemplateData = $templateData;
		if (WorkflowTemplateDraftTable::hasRestoredMetadata($draft))
		{
			$live = WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['TYPE', ...$fields]])->fetch();
			if ($live !== false && $live['TYPE'] === WorkflowTemplateType::Nodes->value)
			{
				// Restored fields overlay the live row on reload and publication; keep only the submitted
				// metadata in sync with the live write made by the caller in the existing transaction.
				foreach ($fields as $field)
				{
					$nextTemplateData[$field] = $live[$field];
				}
			}
		}

		$ownedFields = AgentOwnedMetadata::readFrom($templateData);
		$remainingFields = array_values(array_diff($ownedFields, $fields));
		if ($remainingFields === $ownedFields && $nextTemplateData === $templateData)
		{
			return $result;
		}

		if ($beforeWrite !== null)
		{
			$guard = $beforeWrite();
			if (!$guard->isSuccess())
			{
				return $guard;
			}
		}

		$draftId = (int)$draft['ID'];
		$nextRevision = (int)$draft['REVISION'] + 1;
		$affected = WorkflowTemplateDraftTable::updateByFilter(
			[
				'=ID' => $draftId,
				'=REVISION' => (int)$draft['REVISION'],
			],
			[
				'TEMPLATE_DATA' => WorkflowTemplateTable::toSerializedForm(
					AgentOwnedMetadata::applyTo($nextTemplateData, $remainingFields),
				),
				'REVISION' => $nextRevision,
			],
		);

		if ($affected === 0)
		{
			$result->addError(ErrorMessage::DRAFT_REVISION_CONFLICT->getCodedError());
		}
		else
		{
			$result->setData([
				'templateDraftId' => $draftId,
				'draftRevision' => $nextRevision,
			]);
		}

		return $result;
	}
}
