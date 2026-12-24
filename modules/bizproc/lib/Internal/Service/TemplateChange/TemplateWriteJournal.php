<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeEventType;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateHistoryService\RecordEventRequest;
use Bitrix\Bizproc\Api\Service\WorkflowTemplateHistoryService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;

final class TemplateWriteJournal
{
	private const JOURNALED_FIELDS = ['ACTIVE', 'AUTO_EXECUTE', 'CONSTANTS', 'VARIABLES', 'PARAMETERS', 'TEMPLATE'];
	private const NAMED_FIELDS = ['NAME', 'DESCRIPTION'];
	private const PROCESS_DATA_FIELDS = ['CONSTANTS', 'VARIABLES', 'PARAMETERS'];
	private const DOCUMENT_TYPE_FIELDS = ['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'];
	private const PARTICIPATION_FIELDS = ['TYPE', 'SYSTEM_CODE'];
	private const DRAFT_ALIGNED_FIELDS = ['CONSTANTS', 'AUTO_EXECUTE'];

	/** @var array<int, bool> */
	private array $journaledTemplates = [];

	public function __construct(
		private readonly WorkflowTemplateHistoryService $historyService = new WorkflowTemplateHistoryService(),
	)
	{
	}

	public function capture(int $templateId, array $fields): ?array
	{
		$journaled = array_values(array_intersect(self::JOURNALED_FIELDS, array_keys($fields)));
		if ($journaled === [])
		{
			return null;
		}

		$aligned = array_values(array_intersect(self::DRAFT_ALIGNED_FIELDS, array_keys($fields)));
		$participation = $this->readRow(
			$templateId,
			array_values(array_unique([...self::PARTICIPATION_FIELDS, ...$aligned])),
		);
		if ($participation === null)
		{
			return null;
		}

		// the write itself may change the participation fields, and the journal judges the state it leaves
		$isJournaled = $this->historyService->isTemplateRowInHistory(
			array_intersect_key($fields, array_flip(self::PARTICIPATION_FIELDS)) + $participation,
		);
		$this->journaledTemplates[$templateId] = $isJournaled;
		if ($isJournaled)
		{
			$before = $this->readRow($templateId, self::selectFor($fields, []));
			if ($before === null)
			{
				return null;
			}

			if (
				!array_key_exists('TEMPLATE', $before)
				&& in_array('TEMPLATE', self::selectFor($fields, $before), true)
			)
			{
				$body = $this->readRow($templateId, ['TEMPLATE']);
				if ($body === null)
				{
					return null;
				}

				$before['TEMPLATE'] = $body['TEMPLATE'] ?? null;
			}

			return $before;
		}

		// an unjournaled template keeps only what the drafts are aligned by, without reading its body
		return $aligned === [] ? null : array_intersect_key($participation, array_flip($aligned));
	}

	/**
	 * The state the write left, read inside its transaction: a write committed by someone else after it
	 * belongs to their own line, not to this one.
	 */
	public function captureAfter(int $templateId, ?array $before): ?array
	{
		return $before === null ? null : $this->readRow($templateId, array_keys($before));
	}

	public function record(
		int $templateId,
		?array $before,
		?array $after,
		TemplateChangeAttribution $attribution,
	): void
	{
		if ($before === null || $after === null || !($this->journaledTemplates[$templateId] ?? false))
		{
			return;
		}

		try
		{
			$entries = TemplateChangeDiffBuilder::buildDiff($before, $after);
			if ($entries !== [])
			{
				$this->historyService->recordEvent(new RecordEventRequest(
					$templateId,
					TemplateChangeEventType::TemplateChange,
					$attribution,
					$entries,
					isTemplateJournaled: true,
				));
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	public function recordCreation(int $templateId, TemplateChangeAttribution $attribution): void
	{
		if ($templateId <= 0)
		{
			return;
		}

		try
		{
			$born = $this->readRow($templateId, ['ACTIVE', ...self::DOCUMENT_TYPE_FIELDS]);
			$entries = $born === null
				? []
				: TemplateChangeDiffBuilder::buildDiff(['ACTIVE' => 'Y'] + $born, $born)
			;

			$this->historyService->recordEvent(
				new RecordEventRequest($templateId, TemplateChangeEventType::Creation, $attribution, $entries),
			);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	private static function selectFor(array $fields, array $previousFields): array
	{
		$journaled = array_values(array_intersect(self::JOURNALED_FIELDS, array_keys($fields)));
		foreach (array_intersect(self::PROCESS_DATA_FIELDS, $journaled) as $field)
		{
			$previous = is_array($previousFields[$field] ?? null) ? $previousFields[$field] : [];
			$next = is_array($fields[$field] ?? null) ? $fields[$field] : [];
			if (array_diff_key($previous, $next) !== [])
			{
				// Key removal can rewrite references in the template, so the history diff needs the body.
				$journaled[] = 'TEMPLATE';
				break;
			}
		}

		return array_values(array_unique([
			...$journaled,
			...array_intersect(self::NAMED_FIELDS, array_keys($fields)),
			...self::DOCUMENT_TYPE_FIELDS,
		]));
	}

	private function readRow(int $templateId, array $select): ?array
	{
		$row = WorkflowTemplateTable::getByPrimary($templateId, ['select' => $select])->fetch();

		return is_array($row) ? $row : null;
	}
}
