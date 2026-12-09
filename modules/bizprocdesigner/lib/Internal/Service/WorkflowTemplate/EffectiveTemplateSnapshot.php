<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Workflow\Template\AgentOwnedMetadata;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;

final class EffectiveTemplateSnapshot
{
	private const EXECUTABLE_FIELDS = ['TEMPLATE', 'PARAMETERS', 'VARIABLES', 'CONSTANTS'];
	private const METADATA_FIELDS = [AgentOwnedMetadata::FIELD_NAME, AgentOwnedMetadata::FIELD_DESCRIPTION];

	private function __construct(private readonly array $fields)
	{
	}

	/**
	 * @param array<string, mixed> $liveFields
	 * @param array<string, mixed>|null $draftRow
	 * @param array<string, mixed> $pilotFields
	 */
	public static function fromSavedFields(array $liveFields, ?array $draftRow, array $pilotFields): self
	{
		$overlay = $draftRow === null ? $pilotFields : ($draftRow['TEMPLATE_DATA'] ?? []);
		$fields = $liveFields;

		foreach (self::EXECUTABLE_FIELDS as $field)
		{
			if (isset($overlay[$field]))
			{
				$fields[$field] = $overlay[$field];
			}
		}

		if ($draftRow !== null)
		{
			$isRestored = WorkflowTemplateDraftTable::hasRestoredMetadata($draftRow);
			foreach (self::METADATA_FIELDS as $field)
			{
				if (isset($overlay[$field]) && AgentOwnedMetadata::isFieldOwned($overlay, $field, $isRestored))
				{
					$fields[$field] = $overlay[$field];
				}
			}
		}

		return new self($fields);
	}

	/** @return array<string, mixed> */
	public function toLegacyFields(): array
	{
		return $this->fields;
	}

	public function getTemplate(): array
	{
		return $this->fields['TEMPLATE'];
	}
}
