<?php

namespace Bitrix\Sign\Repository\HandOut;

use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
use Bitrix\Sign\Internal\HandOut\SourceTable;
use Bitrix\Sign\Item\HandOut\Source;

class SourceRepository
{
	public function add(Source $source): Result
	{
		if (
			$source->id !== null
			|| $source->handOutId < 1
			|| $source->sourceDocumentId < 1
			|| $source->position < 0
			|| $source->snapshot === []
		)
		{
			return (new Result())->addError(new Error('Invalid hand-out source'));
		}

		try
		{
			if (strlen(Json::encode($source->snapshot, 0)) > 60000)
			{
				return (new Result())->addError(new Error('Current document snapshot is too large'));
			}
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('Unable to encode current document snapshot'));
		}

		$result = SourceTable::add([
			'HAND_OUT_ID' => $source->handOutId,
			'SOURCE_DOCUMENT_ID' => $source->sourceDocumentId,
			'TEMPLATE_ID' => $source->templateId,
			'POSITION' => $source->position,
			'SNAPSHOT' => $source->snapshot,
			'SERVICE_DOCUMENT_ID' => $source->serviceDocumentId,
		]);
		if ($result->isSuccess())
		{
			$source->id = (int)$result->getId();
		}

		return $result;
	}

	/**
	 * @return list<Source>
	 */
	public function listByHandOutId(int $handOutId): array
	{
		if ($handOutId < 1)
		{
			return [];
		}

		return array_map(
			$this->extractFromRow(...),
			SourceTable::query()
				->setSelect(['*'])
				->where('HAND_OUT_ID', $handOutId)
				->addOrder('POSITION')
				->addOrder('ID')
				->fetchAll(),
		);
	}

	/**
	 * @param list<int> $handOutIds
	 * @return list<Source>
	 */
	public function listByHandOutIds(array $handOutIds): array
	{
		$handOutIds = array_values(array_unique(array_filter(
			array_map('intval', $handOutIds),
			static fn(int $handOutId): bool => $handOutId > 0,
		)));
		if ($handOutIds === [])
		{
			return [];
		}

		return array_map(
			$this->extractFromRow(...),
			SourceTable::query()
				->setSelect(['*'])
				->whereIn('HAND_OUT_ID', $handOutIds)
				->addOrder('HAND_OUT_ID')
				->addOrder('POSITION')
				->addOrder('ID')
				->fetchAll(),
		);
	}

	/**
	 * @param array<int, list<int>> $documentIdsByHandOutId
	 * @return list<Source>
	 */
	public function listByHandOutAndDocumentIds(array $documentIdsByHandOutId): array
	{
		$filter = (new ConditionTree())->logic(ConditionTree::LOGIC_OR);
		$hasPairs = false;
		foreach ($documentIdsByHandOutId as $handOutId => $documentIds)
		{
			$handOutId = (int)$handOutId;
			$documentIds = array_values(array_unique(array_filter(
				array_map('intval', $documentIds),
				static fn(int $documentId): bool => $documentId > 0,
			)));
			if ($handOutId < 1 || $documentIds === [])
			{
				continue;
			}
			$filter->where(
				(new ConditionTree())
					->where('HAND_OUT_ID', $handOutId)
					->whereIn('SOURCE_DOCUMENT_ID', $documentIds),
			);
			$hasPairs = true;
		}
		if (!$hasPairs)
		{
			return [];
		}

		return array_map(
			$this->extractFromRow(...),
			SourceTable::query()
				->setSelect(['*'])
				->where($filter)
				->addOrder('HAND_OUT_ID')
				->addOrder('POSITION')
				->addOrder('ID')
				->fetchAll(),
		);
	}

	public function findByHandOutAndDocument(int $handOutId, int $sourceDocumentId): ?Source
	{
		if ($handOutId < 1 || $sourceDocumentId < 1)
		{
			return null;
		}

		$row = SourceTable::query()
			->setSelect(['*'])
			->where('HAND_OUT_ID', $handOutId)
			->where('SOURCE_DOCUMENT_ID', $sourceDocumentId)
			->setLimit(1)
			->fetch()
		;

		return $row ? $this->extractFromRow($row) : null;
	}

	public function setServiceDocumentId(Source $source, int $serviceDocumentId): Result
	{
		if ($source->id === null || $serviceDocumentId < 1)
		{
			return (new Result())->addError(new Error('Hand-out source is not saved'));
		}

		$result = SourceTable::update($source->id, ['SERVICE_DOCUMENT_ID' => $serviceDocumentId]);
		if ($result->isSuccess())
		{
			$source->serviceDocumentId = $serviceDocumentId;
		}

		return $result;
	}

	private function extractFromRow(array $row): Source
	{
		return new Source(
			handOutId: (int)$row['HAND_OUT_ID'],
			sourceDocumentId: (int)$row['SOURCE_DOCUMENT_ID'],
			position: (int)$row['POSITION'],
			snapshot: is_array($row['SNAPSHOT'] ?? null) ? $row['SNAPSHOT'] : [],
			templateId: isset($row['TEMPLATE_ID']) ? (int)$row['TEMPLATE_ID'] : null,
			serviceDocumentId: isset($row['SERVICE_DOCUMENT_ID']) ? (int)$row['SERVICE_DOCUMENT_ID'] : null,
			id: (int)$row['ID'],
		);
	}
}
