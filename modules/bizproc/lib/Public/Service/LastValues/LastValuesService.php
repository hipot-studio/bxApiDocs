<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\LastValues;

use Bitrix\Bizproc\Internal\Config\LastValues;
use Bitrix\Bizproc\Internal\Model\LastValues\WorkflowLastValuesTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Internal\Service\LastValues\CaptureService;
use Bitrix\Bizproc\Public\Service\LastValues\Dto\Snapshot;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Psr\Log\LoggerInterface;

/**
 * Public reading of accepted trigger events and finished classic runs. Inspector callers authorize
 * the template; trigger replay also requires publication rights here.
 */
class LastValuesService
{
	private const LOGGER_ID = 'bizproc.last_values';

	private LastValues $config;
	private ?LoggerInterface $logger = null;

	public function __construct(
		?LastValues $config = null,
		private readonly TemplateAccessService $templateAccess = new TemplateAccessService(),
	)
	{
		$this->config = $config ?? new LastValues();
	}

	/**
	 * Availability of the inspector. The values are always captured now; bizprocdesigner of any version
	 * still asks for it.
	 *
	 * @deprecated always true
	 */
	public function isAvailable(): bool
	{
		return true;
	}

	/**
	 * Values of the latest accepted event or finished classic run; a trigger node of the published template
	 * narrows it to the latest event of that node. An empty map is the regular answer - no run yet,
	 * an outdated snapshot or an inaccessible source document; nothing is thrown outwards, so a reading
	 * failure cannot break the caller.
	 *
	 * @return array<string, array{
	 *     value: string|int|float|bool|array,
	 *     type: string,
	 *     multiple: bool,
	 *     truncated: bool,
	 *     totalCount: int|null,
	 * }> expression => captured value
	 */
	public function getValues(int $templateId, int $userId, ?string $blockId = null): array
	{
		return $this->getInspectorSnapshot($templateId, $userId, $blockId)?->values ?? [];
	}

	public function getInspectorSnapshot(int $templateId, int $userId, ?string $blockId = null): ?Snapshot
	{
		if ($templateId <= 0)
		{
			return null;
		}

		try
		{
			$row = $this->readLatest($templateId, $this->isTriggerNode($templateId, $blockId) ? $blockId : null);
			if ($row === null || $this->unavailableReason($row) !== null
				|| !$this->isActualVersion($templateId, $row) || !$this->canReadSourceDocument($row, $userId))
			{
				return null;
			}

			return $this->makeSnapshot($row);
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()?->warning(
				'Bizproc last values reading failed for template {templateId}: {message}',
				['templateId' => $templateId, 'message' => $exception->getMessage()],
			);

			return null;
		}
	}

	public function getTriggerSnapshot(int $templateId, string $blockId, int $userId): Snapshot
	{
		if (!Feature::isEnabled(ProcessDebuggerFlag::class) || $templateId <= 0 || $blockId === '')
		{
			return new Snapshot('unavailable', 'missing');
		}

		if (!$this->templateAccess->canPublish($templateId, $userId))
		{
			throw new AccessDeniedException();
		}

		try
		{
			$row = $this->readLatest($templateId, $blockId);
			if ($row === null || !$this->canReadSourceDocument($row, $userId))
			{
				return new Snapshot('unavailable', 'missing');
			}
			if (!$this->isActualVersion($templateId, $row))
			{
				return new Snapshot('unavailable', 'incompatible');
			}
			$reason = $this->unavailableReason($row);
			if ($reason !== null)
			{
				return new Snapshot('unavailable', $reason);
			}

			return $this->makeSnapshot($row);
		}
		catch (\Throwable)
		{
			return new Snapshot('unavailable', 'missing');
		}
	}

	private function readLatest(int $templateId, ?string $blockId = null): ?array
	{
		$query = WorkflowLastValuesTable::query()
			->setSelect(['*'])
			->where('TEMPLATE_ID', $templateId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
		;
		if ($blockId !== null)
		{
			$query->where('BLOCK_ID', $blockId)->where('CAPTURE_KIND', 'trigger');
		}

		return $query->fetch() ?: null;
	}

	private function isTriggerNode(int $templateId, ?string $blockId): bool
	{
		if ($blockId === null || $blockId === '')
		{
			return false;
		}
		$template = WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['TEMPLATE']])->fetch();
		$tree = $template['TEMPLATE'] ?? [];
		$type = (string)(\CBPWorkflowTemplateLoader::findActivityByName($tree, $blockId)['Type'] ?? '');

		return $type !== '' && \CBPRuntime::getRuntime()->isTriggerActivity($type);
	}

	private function unavailableReason(array $row): ?string
	{
		if ($row['CAPTURE_KIND'] !== 'trigger')
		{
			return null;
		}
		$triggeredAt = $row['TRIGGERED_AT'] ?? null;
		if (!$triggeredAt instanceof DateTime)
		{
			return 'missing';
		}
		$age = time() - $triggeredAt->getTimestamp();
		if ($row['CAPTURE_STATE'] === 'pending')
		{
			return $age >= $this->config->getPendingTtl() ? 'expired' : 'pending';
		}
		if ($row['CAPTURE_STATE'] !== 'ready')
		{
			return 'missing';
		}

		return $age >= $this->config->getRetentionDays() * 86400 ? 'expired' : null;
	}

	private function isActualVersion(int $templateId, array $row): bool
	{
		$template = WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['MODIFIED']])->fetch();
		$modified = $template['MODIFIED'] ?? null;
		if (!$modified instanceof DateTime)
		{
			return false;
		}
		if ($row['CAPTURE_KIND'] !== 'trigger')
		{
			$versionKey = $row['VERSION_KEY'] ?? null;
			if (!$versionKey instanceof DateTime || $modified->getTimestamp() !== $versionKey->getTimestamp())
			{
				return false;
			}
			if (empty($row['VERSION_HASH']))
			{
				return true;
			}
		}
		$executableHash = CaptureService::getExecutableHash($templateId, $modified->getTimestamp());

		return $executableHash !== null && hash_equals($executableHash, (string)$row['VERSION_HASH']);
	}

	private function makeSnapshot(array $row): Snapshot
	{
		return new Snapshot(
			state: 'ready',
			id: (int)$row['ID'],
			templateId: (int)$row['TEMPLATE_ID'],
			blockId: (string)$row['BLOCK_ID'],
			workflowId: (string)$row['WORKFLOW_ID'],
			versionKey: $row['VERSION_KEY']->getTimestamp(),
			versionHash: $row['VERSION_HASH'],
			captureKind: $row['CAPTURE_KIND'],
			values: $this->decodeMap($row['VALUES_DATA']),
			documentValues: $this->decodeMap($row['DOCUMENT_DATA']),
			triggerValues: $this->decodeMap($row['TRIGGER_VALUES_DATA']),
			schema: $this->decodeMap($row['SCHEMA_DATA']),
			omitted: $this->decodeMap($row['OMITTED_DATA']),
			triggeredAt: ($row['TRIGGERED_AT'] ?? null)?->getTimestamp(),
			completedAt: ($row['COMPLETED_AT'] ?? null)?->getTimestamp(),
			sourceDocumentId: [(string)$row['MODULE_ID'], (string)$row['ENTITY'], (string)$row['DOCUMENT_ID']],
		);
	}

	private function decodeMap(?string $data): array
	{
		if ($data === null)
		{
			return [];
		}
		$decoded = Json::decode($data);

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * Deny by default: values of unknown origin are not handed out. A snapshot without a source document
	 * has nothing to authorize against, and the capture never writes one, so this is the same refusal the
	 * caller already gets for an inaccessible document - an empty map, not a distinguishable answer.
	 */
	private function canReadSourceDocument(array $row, int $userId): bool
	{
		$documentId = (string)($row['DOCUMENT_ID'] ?? '');
		if ($documentId === '')
		{
			return false;
		}

		$documentId = [(string)($row['MODULE_ID'] ?? ''), (string)($row['ENTITY'] ?? ''), $documentId];
		if (!\CBPDocument::canUserOperateDocument(
			\CBPCanUserOperateOperation::ReadDocument,
			$userId,
			$documentId,
		))
		{
			return false;
		}

		return \CBPRuntime::getRuntime()->getDocumentService()->isDocumentExists($documentId);
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics to,
	 * so the reading skips it instead of feeding a NullLogger.
	 */
	private function getLogger(): ?LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
