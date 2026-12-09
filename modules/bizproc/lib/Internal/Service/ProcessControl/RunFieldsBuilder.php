<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;

/**
 * The common fields of an event for the handlers, as plain values the queue of the starts carries: ids and
 * timestamps. The link to the run and the name of its status are built by the node in the hit it runs in
 * ({@see \Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger}).
 */
class RunFieldsBuilder
{
	private const RUN_REFERENCE = 'PROCESS_CONTROL_RUN';

	/**
	 * The name of the template and the start of the run are read by one query; the rest is in the event.
	 *
	 * The times are int Unix timestamps: EventAt is the moment of the event, StartedAt the start of the run
	 * from its state, null when unknown. The event of the start of a run is the start itself, so a run removed
	 * before its event is handled keeps the moment of the event as its start. An event without a run (run = null)
	 * fills TemplateId and TemplateName by the source template and EventAt; every field of the run
	 * ({@see ProcessControlTrigger::getRunFieldNames()}) is null then.
	 *
	 * @return array<string, mixed> by the field names of {@see ProcessControlTrigger}
	 */
	public function build(ProcessControlEvent $event): array
	{
		$run = $event->run;
		[$templateName, $startedAt] = $this->readTemplateAndStart($event->sourceTemplateId, $run?->workflowId);
		if ($startedAt === null && $run !== null && $event->kind === ProcessControlEventKind::RunStarted)
		{
			$startedAt = $event->occurredAt->getTimestamp();
		}
		$documentId = $run === null ? null : (string)($run->complexDocumentId[2] ?? '');
		$documentType = $run === null ? null : (string)($run->complexDocumentType[2] ?? '');

		return [
			ProcessControlTrigger::FIELD_WORKFLOW_ID => $run?->workflowId,
			ProcessControlTrigger::FIELD_WORKFLOW_STATUS => $run?->status,
			ProcessControlTrigger::FIELD_TEMPLATE_ID => $event->sourceTemplateId,
			ProcessControlTrigger::FIELD_TEMPLATE_NAME => $templateName,
			ProcessControlTrigger::FIELD_DOCUMENT_ID => $documentId,
			ProcessControlTrigger::FIELD_DOCUMENT_TYPE => $documentType,
			ProcessControlTrigger::FIELD_STARTED_BY => $run?->startedBy,
			ProcessControlTrigger::FIELD_STARTED_AT => $startedAt,
			ProcessControlTrigger::FIELD_EVENT_AT => $event->occurredAt->getTimestamp(),
		];
	}

	/**
	 * @return array{0: string, 1: ?int} the name of the template and the timestamp of the start of the run
	 */
	private function readTemplateAndStart(int $templateId, ?string $workflowId): array
	{
		$query
			= WorkflowTemplateTable::query()
				->setSelect(['NAME'])
				->where('ID', $templateId)
				->setLimit(1)
		;

		if ($workflowId !== null && $workflowId !== '')
		{
			$query
				->registerRuntimeField(new Reference(
					self::RUN_REFERENCE,
					WorkflowStateTable::class,
					Join::on('this.ID', 'ref.WORKFLOW_TEMPLATE_ID')->where('ref.ID', $workflowId),
					['join_type' => Join::TYPE_LEFT],
				))
				->addSelect(self::RUN_REFERENCE . '.STARTED', 'RUN_STARTED')
			;
		}

		$row = $query->fetch();
		$startedAt = $row['RUN_STARTED'] ?? null;

		return [
			(string)($row['NAME'] ?? ''),
			$startedAt instanceof DateTime ? $startedAt->getTimestamp() : null,
		];
	}
}
