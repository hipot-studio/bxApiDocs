<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\Application;
use Bitrix\Main\Result;

final class WriteBoundary
{
	private static array $lockedSnapshots = [];

	/**
	 * $rowLocked - the caller already holds the row lock of the template in the current transaction and has
	 * verified the row with it; the boundary then takes no lock of its own.
	 * $keepsBody - the operation does not write the body of the template, so the stored body is not read up front:
	 * the operation gets null instead of it unless the draft has one, and {@see self::read()} reads it on demand.
	 * $sharesDraft - the operation writes no draft of the template before it opens a nested boundary for it, so the
	 * nested boundary takes the draft of this snapshot instead of reading it again.
	 */
	public function withinLockedTemplate(
		int $templateId,
		\Closure $operation,
		bool $rowLocked = false,
		bool $keepsBody = false,
		bool $sharesDraft = false,
	): Result
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if ($templateId > 0 && !$rowLocked && !WorkflowTemplateTable::lockRow($templateId))
			{
				$this->rollback();

				return (new Result())->addError(
					\Bitrix\Bizproc\Api\Enum\ErrorMessage::TEMPLATE_NOT_FOUND->getCodedError(['#ID#' => $templateId]),
				);
			}
			$outer = isset(self::$lockedSnapshots[$templateId]) ? end(self::$lockedSnapshots[$templateId]) : null;
			if ($outer !== null && $outer['sharesDraft'])
			{
				$draft = $outer['draft'];
			}
			elseif ($templateId > 0)
			{
				$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
			}
			else
			{
				$draft = null;
			}
			$old = $draft['TEMPLATE_DATA']['TEMPLATE'] ?? null;
			if (!is_array($old))
			{
				$old = $keepsBody ? null : ($templateId > 0 ? $this->readStoredBody($templateId) : []);
			}
			self::$lockedSnapshots[$templateId][] = [
				'template' => $old,
				'draft' => $draft,
				'sharesDraft' => $sharesDraft,
			];
			try
			{
				$result = $operation($old);
			}
			finally
			{
				array_pop(self::$lockedSnapshots[$templateId]);
				if (self::$lockedSnapshots[$templateId] === [])
				{
					unset(self::$lockedSnapshots[$templateId]);
				}
			}
			if (!$result->isSuccess())
			{
				$this->rollback();

				return $result;
			}
			$connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			$this->rollback();

			throw $exception;
		}
	}

	private function rollback(): void
	{
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (\Bitrix\Main\DB\TransactionException)
		{
		}
	}

	public function read(int $templateId): array
	{
		if (isset(self::$lockedSnapshots[$templateId]))
		{
			$level = array_key_last(self::$lockedSnapshots[$templateId]);

			// a snapshot without the body belongs to an operation that keeps it: under the lock it is the stored one
			return self::$lockedSnapshots[$templateId][$level]['template'] ??= $this->readStoredBody($templateId);
		}
		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		if (is_array($draft['TEMPLATE_DATA']['TEMPLATE'] ?? null))
		{
			return $draft['TEMPLATE_DATA']['TEMPLATE'];
		}

		return $this->readStoredBody($templateId);
	}

	private function readStoredBody(int $templateId): array
	{
		$row = WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['TEMPLATE']])->fetch();

		return $row['TEMPLATE'] ?? [];
	}

	public function readDraft(int $templateId): ?array
	{
		if (isset(self::$lockedSnapshots[$templateId]))
		{
			return end(self::$lockedSnapshots[$templateId])['draft'];
		}

		return WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
	}
}
