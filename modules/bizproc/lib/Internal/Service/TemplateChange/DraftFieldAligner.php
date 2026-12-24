<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;

final class DraftFieldAligner
{
	private const ALIGNED_FIELDS = ['CONSTANTS', 'AUTO_EXECUTE'];
	private const KEYED_FIELDS = ['CONSTANTS'];

	/**
	 * Runs in the transaction of the template write, under its row lock, so a later write of the template aligns
	 * the drafts after this one. A failure undoes only the alignment, is logged and leaves the save alone.
	 */
	public function align(int $templateId, ?array $before, ?array $after): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->alignDrafts($templateId, $before ?? [], $after ?? []);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}

	private function alignDrafts(int $templateId, array $before, array $after): void
	{
		$written = array_filter(
			array_intersect_key($after, array_flip(self::ALIGNED_FIELDS)),
			static fn(mixed $value, string $field): bool => ($before[$field] ?? null) !== $value,
			ARRAY_FILTER_USE_BOTH,
		);
		if ($written === [] || $templateId <= 0)
		{
			return;
		}

		foreach ($this->getDraftIds($templateId) as $draftId)
		{
			$this->alignDraft($draftId, $before, $written);
		}
	}

	/**
	 * @return int[]
	 */
	private function getDraftIds(int $templateId): array
	{
		return array_map('intval', array_column(
			WorkflowTemplateDraftTable::getList([
				'select' => ['ID'],
				'filter' => ['=TEMPLATE_ID' => $templateId],
			])->fetchAll(),
			'ID',
		));
	}

	private function alignDraft(int $draftId, array $before, array $written): void
	{
		$draft = WorkflowTemplateDraftTable::getByPrimary($draftId, ['select' => ['REVISION', 'TEMPLATE_DATA']])
			->fetch()
		;
		$data = $draft['TEMPLATE_DATA'] ?? null;
		if (!is_array($data))
		{
			return;
		}

		$aligned = $this->alignData($data, $before, array_intersect_key($written, $data));
		if ($aligned === $data)
		{
			return;
		}

		WorkflowTemplateDraftTable::updateByFilter(
			['=ID' => $draftId, '=REVISION' => (int)$draft['REVISION']],
			['TEMPLATE_DATA' => WorkflowTemplateTable::toSerializedForm($aligned)],
		);
	}

	private function alignData(array $data, array $before, array $written): array
	{
		foreach ($written as $field => $value)
		{
			$data[$field] = in_array($field, self::KEYED_FIELDS, true)
				? $this->alignChangedKeys(
					$this->asArray($data[$field]),
					$this->asArray($before[$field] ?? null),
					$this->asArray($value),
				)
				: $value
			;
		}

		return $data;
	}

	private function alignChangedKeys(array $draft, array $before, array $after): array
	{
		foreach (array_keys($before + $after) as $key)
		{
			if (($before[$key] ?? null) === ($after[$key] ?? null))
			{
				continue;
			}

			if (array_key_exists($key, $after))
			{
				$draft[$key] = $after[$key];
			}
			else
			{
				unset($draft[$key]);
			}
		}

		return $draft;
	}

	private function asArray(mixed $value): array
	{
		return is_array($value) ? $value : [];
	}
}
