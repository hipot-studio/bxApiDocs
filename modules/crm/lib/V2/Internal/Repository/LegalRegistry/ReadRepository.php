<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\LegalRegistry;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\WebForm\Internals\FormTable;
use Bitrix\Crm\V2\Internal\Access\LegalRegistry\RegistryAccess;
use Bitrix\Crm\V2\Internal\Model\LegalRegistry\{
	DocumentTable, EventTable, FactTable, SourceTable, SubmissionTable, SubjectLinkTable, SubjectTable,
	UsageTable, VersionTable,
};
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\SubmissionService;
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\RegistryScope;
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\FormSourceGateway;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\{
	CatalogChoice, CatalogDocument, CatalogListItem, CatalogMetadata, FormUsage, RegistryResult,
};
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\SubjectReference;
use Bitrix\Main\ORM\Fields\{ExpressionField, IntegerField};
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\{Condition, ConditionTree};
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Application;
use Bitrix\Main\Provider\Params\GridParams;
use Bitrix\Main\Provider\Params\FilterInterface;
use Bitrix\Main\Provider\Params\Pager;

/** Internal queries apply staff ACL before counts, keyset paging and hydration. */
final class ReadRepository
{
	/** Counts a normalized export scope without hydrating facts, documents or versions. */
	public function getExportCount(RegistryAccess $access, array $settings): int
	{
		$query = $this->exportQuery($access, $settings);
		if ($settings['scope'] === 'selected')
		{
			$count = 0;
			foreach (array_chunk($settings['selectedIds'], 300) as $ids)
			{
				$count += (int)(clone $query)->whereIn('ID', $ids)->queryCountTotal();
			}

			return $count;
		}

		return (int)$query->queryCountTotal();
	}

	/** One ordered scalar rowset is the sole membership and count source for a new manifest. */
	public function getExportIds(RegistryAccess $access, array $settings): \Bitrix\Main\DB\Result
	{
		$query = $this->exportQuery($access, $settings);
		if ($settings['scope'] === 'selected')
		{
			$selection = (new ConditionTree())->logic('or');
			foreach (array_chunk($settings['selectedIds'], 300) as $ids)
			{
				$selection->whereIn('ID', $ids);
			}
			$query->where($selection);
		}

		return $query->setSelect(['ID'])->setOrder(['ID' => $settings['order']['id']])->exec();
	}

	/** Rechecks a bounded manifest batch independently of the original mutable filters. */
	public function canExportIds(RegistryAccess $access, string $list, array $ids): bool
	{
		if ($ids === [] || count($ids) > 300)
		{
			return false;
		}
		$query = $this->exportQuery($access, ['list' => $list, 'filters' => []]);

		return (int)$query->whereIn('ID', $ids)->queryCountTotal() === count($ids);
	}

	private function exportQuery(RegistryAccess $access, array $settings): Query
	{
		if (!$access->canReadForm() || ($settings['list'] === 'catalog' && !$access->canExportCatalog()))
		{
			throw new \RuntimeException('NOT_FOUND_OR_DENIED');
		}
		if ($settings['list'] === 'registry')
		{
			$query = $this->filteredFacts($settings['filters'])->setSelect(['ID']);
			$query = $this->factScope($access, $query, true, true);
		}
		else
		{
			$filter = new class($settings['filters']) implements FilterInterface {
				public function __construct(private readonly array $filters)
				{
				}

				public function prepareFilter(): ConditionTree
				{
					$tree = new ConditionTree();
					foreach (['id' => 'ID', 'name' => 'NAME', 'responsible' => 'RESPONSIBLE_ID',
						'tags' => 'TAGS'] as $key => $column)
					{
						if (isset($this->filters[$key]))
						{
							$tree->where($column, $this->filters[$key]);
						}
					}

					return $tree;
				}
			};
			[$conditions] = self::grid(new GridParams(new Pager(1), $filter),
				['ID', 'NAME', 'RESPONSIBLE_ID', 'TAGS']);
			$query = $this->filteredDocuments($conditions, $settings['filters']['query'] ?? '');
		}

		return $query;
	}

	public function getFacts(int $userId, GridParams $params): RegistryResult
	{
		try
		{
			$access = RegistryAccess::forUser($userId);
			if ($userId <= 0 || !$access->canReadForm()) { return SubmissionService::error('NOT_FOUND_OR_DENIED'); }
			[$filter, $cursor, $direction, $limit] = self::grid($params,
				['ID', 'DOCUMENT_ID', 'VERSION_ID', 'SUBMISSION_ID', 'SUBJECT_ID']);
			$query = FactTable::query()->setSelect(['*'])->where($filter);
			$count = (int)$this->factScope($access, clone $query, true)->queryCountTotal();
			$query = $this->factScope($access, $query);
			if ($cursor !== null) { $query->where('ID', $direction === 'ASC' ? '>' : '<', $cursor); }
			$rows = $query->setOrder(['ID' => $direction])->setLimit($limit + 1)->fetchAll();
			$more = count($rows) > $limit;
			if ($more) { array_pop($rows); }
			$facts = $this->hydrate($rows); $ids = array_map(static fn($fact): int => $fact->id, $facts);

			return (new RegistryResult())->setFacts($facts)->setFactIds($ids)->setTotalCount($count)
				->setNextCursor($more ? $ids[array_key_last($ids)] : null)
			;
		}
		catch (\InvalidArgumentException|\Bitrix\Main\ArgumentException)
		{
			return SubmissionService::error('INVALID_PAYLOAD');
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	public function getFilteredFacts(int $userId, array $scope, ?int $cursor, int $limit): RegistryResult
	{
		try
		{
			$access = RegistryAccess::forUser($userId);
			if ($userId <= 0 || !$access->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($limit < 1 || $limit > 100 || ($cursor !== null && ($cursor <= 0 || $cursor > 2147483647)))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			$scope = RegistryScope::normalize($scope);
			$query = $this->filteredFacts($scope);
			$count = (int)$this->factScope($access, clone $query, true)->queryCountTotal();
			$query = $this->factScope($access, $query);
			if ($cursor !== null)
			{
				$query->where('ID', '>', $cursor);
			}
			$rows = $query->setOrder(['ID' => 'ASC'])->setLimit($limit + 1)->fetchAll();
			$more = count($rows) > $limit;
			if ($more)
			{
				array_pop($rows);
			}
			$facts = $this->hydrate($rows);
			$ids = array_map(static fn($fact): int => $fact->id, $facts);

			return (new RegistryResult())->setFacts($facts)->setFactIds($ids)->setTotalCount($count)
				->setNextCursor($more ? $ids[array_key_last($ids)] : null)
			;
		}
		catch (\InvalidArgumentException|\Bitrix\Main\ArgumentException)
		{
			return SubmissionService::error('INVALID_PAYLOAD');
		}
		catch (\Throwable)
		{
			return SubmissionService::error('STORAGE_ERROR');
		}
	}

	/** Builds one SQL scope shared by the total and the page; all stored sources are CRM forms. */
	private function filteredFacts(array $scope): Query
	{
		$query = FactTable::query()->setSelect(['*']);
		foreach (['documentId' => 'DOCUMENT_ID', 'versionId' => 'VERSION_ID'] as $key => $field)
		{
			if (isset($scope[$key]))
			{
				$query->where($field, $scope[$key]);
			}
		}
		foreach (['dateFrom' => '>=', 'dateTo' => '<'] as $key => $operator)
		{
			if (isset($scope[$key]))
			{
				$date = new \DateTimeImmutable($scope[$key]);
				$query->where('ACCEPTED_AT', $operator, new SqlExpression('?s', $date->format('Y-m-d H:i:s.u')));
			}
		}
		if (isset($scope['subjectId']))
		{
			$links = SubjectLinkTable::query()->setSelect(['SUBJECT_ID'])->where('IS_CURRENT', true)
				->where('ENTITY_ID', $scope['subjectId'])
				->whereIn('ENTITY_TYPE_ID', isset($scope['subjectTypeId']) ? [$scope['subjectTypeId']] : [1, 3])
			;
			$subjects = SubjectTable::query()->setSelect(['ID'])
				->registerRuntimeField(new ExpressionField('LEGAL_ROOT', 'COALESCE(%s, %s)', ['CANONICAL_ID', 'ID']))
				->whereIn('LEGAL_ROOT', $links)
			;
			$query->whereIn('SUBJECT_ID', $subjects);
		}
		if (isset($scope['sourceId']) || isset($scope['formId']))
		{
			$submissions = SubmissionTable::query()->setSelect(['ID']);
			if (isset($scope['sourceId']))
			{
				$submissions->where('SOURCE_ID', $scope['sourceId']);
			}
			if (isset($scope['formId']))
			{
				$sources = SourceTable::query()->setSelect(['ID'])->where('FORM_ID', $scope['formId']);
				$submissions->whereIn('SOURCE_ID', $sources);
			}
			$query->whereIn('SUBMISSION_ID', $submissions);
		}
		if (isset($scope['status']))
		{
			$this->filterFactStatus($query, $scope['status']);
		}

		return $query;
	}

	/** Mirrors hydrate's precedence: fact or canonical-subject revocation, then expiry. */
	private function filterFactStatus(Query $query, string $status): void
	{
		$revoked = new ExpressionField('LEGAL_REVOKED',
			"CASE WHEN EXISTS(SELECT 1 FROM b_crm_legal_event e WHERE e.KIND = 'revoke'"
			. ' AND e.FACT_ID = %s) OR EXISTS(SELECT 1 FROM b_crm_legal_event e'
			. ' INNER JOIN b_crm_legal_subject a ON a.ID = e.SUBJECT_ID'
			. ' INNER JOIN b_crm_legal_subject s ON COALESCE(s.CANONICAL_ID, s.ID) = COALESCE(a.CANONICAL_ID, a.ID)'
			. " WHERE e.KIND = 'revoke' AND e.FACT_ID IS NULL AND s.ID = %s)"
			. ' THEN 1 ELSE 0 END', ['ID', 'SUBJECT_ID']);
		$query->registerRuntimeField($revoked->configureValueType(IntegerField::class))
			->where('LEGAL_REVOKED', $status === 'revoked' ? 1 : 0)
		;
		if ($status === 'revoked')
		{
			return;
		}
		$now = new SqlExpression('?s', gmdate('Y-m-d H:i:s'));
		if ($status === 'expired')
		{
			$query->whereNotNull('EXPIRES_AT')->where('EXPIRES_AT', '<=', $now);
		}
		else
		{
			$query->where((new ConditionTree())->logic('or')->whereNull('EXPIRES_AT')->where('EXPIRES_AT', '>', $now));
		}
	}

	public function getFact(int $userId, int $id): RegistryResult
	{
		try
		{
			$access = RegistryAccess::forUser($userId);
			if ($userId <= 0 || $id <= 0 || $id > 2147483647 || !$access->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$row = $this->factScope($access, FactTable::query()->setSelect(['*'])->where('ID', $id))->fetch();
			if (!$row) { return SubmissionService::error('NOT_FOUND_OR_DENIED'); }

			return (new RegistryResult())->setFacts($this->hydrate([$row]))->setFactIds([$id]);
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	/** Returns complete, currently readable facts for a bounded exact-ID batch. */
	public function getFactsByIds(int $userId, array $ids): RegistryResult
	{
		try
		{
			if (!self::validExactIds($ids))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			$access = RegistryAccess::forUser($userId);
			if ($userId <= 0 || !$access->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$rows = $this->factScope($access, FactTable::query()->setSelect(['*'])->whereIn('ID', $ids))
				->fetchAll();
			if (count($rows) !== count($ids))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$facts = [];
			foreach ($this->hydrate($rows) as $fact)
			{
				$facts[$fact->id] = $fact;
			}
			$ordered = [];
			foreach ($ids as $id)
			{
				if (!isset($facts[$id]))
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$ordered[] = $facts[$id];
			}

			return (new RegistryResult())->setFacts($ordered)->setFactIds($ids);
		}
		catch (\Throwable)
		{
			return SubmissionService::error('STORAGE_ERROR');
		}
	}

	/** Returns a hint only; the revoke command independently checks current bindings under locks. */
	public function getFactCapabilities(int $userId, int $factId): array
	{
		try
		{
			$result = $this->getFact($userId, $factId);
			$fact = $result->getFacts()[0] ?? null;
			if (!$result->isSuccess() || $fact === null || $fact->status !== 'accepted')
			{
				return ['canRevoke' => false];
			}
			$access = RegistryAccess::forUser($userId);
			if (!$access->canEditForm())
			{
				return ['canRevoke' => false];
			}
			$row = FactTable::query()->setSelect(['SUBJECT_ID'])->where('ID', $factId)->fetch();

			return ['canRevoke' => $row && $access->canUpdateSubject((int)$row['SUBJECT_ID'])];
		}
		catch (\Throwable)
		{
			return ['canRevoke' => false];
		}
	}

	/** Reads only link metadata, reapplying fact visibility before any related lookup. */
	public function getFactReadMetadata(int $userId, array $factIds): array
	{
		if (!array_is_list($factIds) || count($factIds) > 100)
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		foreach ($factIds as $id)
		{
			if (!is_int($id) || $id <= 0 || $id > 2147483647)
			{
				throw new \InvalidArgumentException('INVALID_PAYLOAD');
			}
		}
		$access = RegistryAccess::forUser($userId);
		if ($factIds === [] || $userId <= 0 || !$access->canReadForm())
		{
			return [];
		}
		$rows = $this->factScope($access, FactTable::query()
			->setSelect(['ID', 'SUBMISSION_ID', 'ORIGINAL_SUBJECT'])->whereIn('ID', $factIds))->fetchAll();
		if ($rows === [])
		{
			return [];
		}
		$submissions = SubmissionTable::query()->setSelect(['ID', 'SOURCE_ID'])
			->whereIn('ID', array_column($rows, 'SUBMISSION_ID'))->fetchAll();
		$sourceBySubmission = array_column($submissions, 'SOURCE_ID', 'ID');
		$sources = SourceTable::query()->setSelect(['ID', 'FORM_ID', 'STATE'])
			->whereIn('ID', array_values($sourceBySubmission))->fetchAll();
		$sources = array_column($sources, null, 'ID');
		$forms = FormSourceGateway::getInstance()->readCurrentForms(
			array_map('intval', array_column($sources, 'FORM_ID')),
		);
		$references = [];
		$idsByType = [];
		foreach ($rows as $row)
		{
			$reference = new SubjectReference(...json_decode($row['ORIGINAL_SUBJECT'], true, 32, JSON_THROW_ON_ERROR));
			$references[(int)$row['ID']] = $reference;
			$idsByType[$reference->entityTypeId][$reference->entityId] = $reference->entityId;
		}
		$readable = [];
		$container = Container::getInstance();
		$permissions = $container->getUserPermissions($userId);
		foreach ($idsByType as $typeId => $ids)
		{
			$factory = $container->getFactory($typeId);
			if ($factory === null)
			{
				continue;
			}
			$permissions->item()->preloadPermissionAttributes((int)$typeId, array_values($ids));
			foreach ($factory->getItems(['select' => ['ID'], 'filter' => ['@ID' => array_values($ids)]]) as $item)
			{
				$readable[$typeId][$item->getId()] = $permissions->item()->canRead($typeId, $item->getId());
			}
		}
		$result = [];
		foreach ($rows as $row)
		{
			$sourceId = $sourceBySubmission[$row['SUBMISSION_ID']] ?? null;
			if ($sourceId === null || !isset($sources[$sourceId]))
			{
				throw new \UnexpectedValueException('STORAGE_ERROR');
			}
			$source = $sources[$sourceId];
			$form = $forms[$source['FORM_ID']];
			$sourceState = $form['exists'] ? $source['STATE'] : 'deleted';
			$reference = $references[(int)$row['ID']];
			$result[(int)$row['ID']] = [
				'sourceState' => $sourceState,
				'sourceUrl' => $sourceState === 'deleted' ? null : $form['url'],
				'subjectReadable' => $readable[$reference->entityTypeId][$reference->entityId] ?? false,
			];
		}

		return $result;
	}

	public function getPending(int $userId, ?int $cursor, int $limit): RegistryResult
	{
		try
		{
			$access = RegistryAccess::forUser($userId);
			if ($userId <= 0 || !$access->canReadForm() || !Container::getInstance()->getUserPermissions($userId)->isAdmin())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($limit < 1 || $limit > 100 || ($cursor !== null && ($cursor <= 0 || $cursor > 2147483647)))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			$query = SubmissionTable::query()->setSelect(['ID', 'SOURCE_ID', 'STATE', 'SERVER_RECEIVED_AT', 'ERROR_CODE'])
				->where('STATE', 'pending')
			;
			$count = (int)(clone $query)->queryCountTotal();
			if ($cursor !== null) { $query->where('ID', '>', $cursor); }
			$rows = $query->setOrder(['ID' => 'ASC'])->setLimit($limit + 1)->fetchAll();
			$more = count($rows) > $limit; if ($more) { array_pop($rows); }
			$sources = self::rowsById(SourceTable::class, array_column($rows, 'SOURCE_ID')); $pending = [];
			foreach ($rows as $row)
			{
				$source = $sources[$row['SOURCE_ID']];
				$pending[] = ['id' => (int)$row['ID'], 'sourceId' => (int)$source['ID'], 'formId' => (int)$source['FORM_ID'],
					'sourceName' => $source['NAME_SNAPSHOT'], 'state' => $row['STATE'],
					'serverReceivedAt' => SubmissionService::immutableDate($row['SERVER_RECEIVED_AT']),
					'errorCode' => $row['ERROR_CODE']];
			}

			return (new RegistryResult())->setPending($pending)->setTotalCount($count)
				->setNextCursor($more ? $pending[array_key_last($pending)]['id'] : null)
			;
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	public function getDocument(int $userId, int $id): RegistryResult
	{
		try
		{
			if ($userId <= 0 || $id <= 0 || $id > 2147483647 || !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$row = DocumentTable::getById($id)->fetch();
			if (!$row) { return SubmissionService::error('NOT_FOUND_OR_DENIED'); }
			$document = $this->documents([$row])[0];

			return (new RegistryResult())->setDocument($document)->setVersions($document->versions);
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	/** Returns complete document histories for a bounded exact-ID batch. */
	public function getDocumentsByIds(int $userId, array $ids): RegistryResult
	{
		try
		{
			if (!self::validExactIds($ids))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$rows = DocumentTable::query()->setSelect(['*'])->whereIn('ID', $ids)->fetchAll();
			if (count($rows) !== count($ids))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$documents = [];
			foreach ($this->documents($rows) as $document)
			{
				$documents[$document->id] = $document;
			}
			$ordered = [];
			foreach ($ids as $id)
			{
				if (!isset($documents[$id]))
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$ordered[] = $documents[$id];
			}

			return (new RegistryResult())->setDocuments($ordered);
		}
		catch (\Throwable)
		{
			return SubmissionService::error('STORAGE_ERROR');
		}
	}

	/** Reads only the requested export columns for the latest versions of exact documents. */
	public function getCatalogExportProjection(int $userId, array $ids, array $fields): \Bitrix\Main\Result
	{
		try
		{
			if (!self::validExactIds($ids))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$metadataFields = ['legalEntityId', 'purpose', 'tags', 'responsibleId'];
			$documentSelect = ['ID'];
			if (in_array('name', $fields, true)) { $documentSelect[] = 'NAME'; }
			if (in_array('status', $fields, true)) { $documentSelect[] = 'ARCHIVED'; }
			if (array_intersect($metadataFields, $fields) !== []) { $documentSelect[] = 'METADATA'; }
			$documents = [];
			$result = DocumentTable::query()->setSelect($documentSelect)->whereIn('ID', $ids)->exec();
			while ($row = $result->fetch())
			{
				$documents[(int)$row['ID']] = $row;
			}
			if (count($documents) !== count($ids))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}

			$idList = implode(',', $ids);
			$result = Application::getConnection()->query(
				'SELECT summary.DOCUMENT_ID, latest.ID AS LATEST_ID, latest.NUMBER AS LATEST_NUMBER, '
				. 'latest.STATE AS LATEST_STATE, published.ID AS CURRENT_ID '
				. 'FROM (SELECT DOCUMENT_ID, MAX(NUMBER) AS LATEST_NUMBER, '
				. "MAX(CASE WHEN STATE = 'published' THEN NUMBER ELSE NULL END) AS CURRENT_NUMBER "
				. 'FROM b_crm_legal_version WHERE DOCUMENT_ID IN (' . $idList . ') GROUP BY DOCUMENT_ID) summary '
				. 'INNER JOIN b_crm_legal_version latest ON latest.DOCUMENT_ID = summary.DOCUMENT_ID '
				. 'AND latest.NUMBER = summary.LATEST_NUMBER '
				. 'LEFT JOIN b_crm_legal_version published ON published.DOCUMENT_ID = summary.DOCUMENT_ID '
				. 'AND published.NUMBER = summary.CURRENT_NUMBER'
			);
			$summaries = [];
			$latestIds = [];
			while ($row = $result->fetch())
			{
				$row = array_change_key_case($row, CASE_UPPER);
				$summaries[(int)$row['DOCUMENT_ID']] = $row;
				$latestIds[] = (int)$row['LATEST_ID'];
			}

			$versionColumns = [
				'text' => 'TEMPLATE', 'label' => 'LABEL', 'url' => 'DISPLAY_URL',
				'languageId' => 'LANGUAGE_ID', 'validFrom' => 'VALID_FROM', 'validTo' => 'VALID_TO',
			];
			$versionSelect = ['ID'];
			foreach ($versionColumns as $field => $column)
			{
				if (in_array($field, $fields, true)) { $versionSelect[] = $column; }
			}
			if (array_intersect(['type', 'provider', 'html', 'templateFields'], $fields) !== [])
			{
				$versionSelect[] = 'DRAFT_SETTINGS';
			}
			if (array_intersect(['expiryRule', 'expiryPeriodUnit', 'expiryPeriodAmount', 'expiryDate'], $fields) !== [])
			{
				$versionSelect[] = 'EXPIRY_RULE';
			}
			$versions = [];
			if (count($versionSelect) > 1 && $latestIds !== [])
			{
				$result = VersionTable::query()->setSelect($versionSelect)->whereIn('ID', $latestIds)->exec();
				while ($row = $result->fetch())
				{
					$versions[(int)$row['ID']] = $row;
				}
				if (count($versions) !== count($latestIds))
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
			}

			return (new \Bitrix\Main\Result())->setData([
				'documents' => $documents, 'summaries' => $summaries, 'versions' => $versions,
			]);
		}
		catch (\Throwable)
		{
			return SubmissionService::error('STORAGE_ERROR');
		}
	}

	/**
	 * @param list<array{documentId: int, versionId: int}> $pairs At most 100 exact pairs.
	 * @return \Bitrix\Main\Result Data: documents[documentId] = {name: string, versionIds: array<int, true>}.
	 */
	public function getDocumentMetadataByPairs(int $userId, array $pairs): \Bitrix\Main\Result
	{
		try
		{
			if (!array_is_list($pairs) || $pairs === [] || count($pairs) > 100)
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			$documentIds = [];
			$versionIds = [];
			foreach ($pairs as $pair)
			{
				if (!is_array($pair) || count($pair) !== 2
					|| !isset($pair['documentId'], $pair['versionId'])
					|| !is_int($pair['documentId']) || $pair['documentId'] <= 0 || $pair['documentId'] > 2147483647
					|| !is_int($pair['versionId']) || $pair['versionId'] <= 0 || $pair['versionId'] > 2147483647)
				{
					return SubmissionService::error('INVALID_PAYLOAD');
				}
				$documentIds[$pair['documentId']] = $pair['documentId'];
				$versionIds[$pair['versionId']] = $pair['versionId'];
			}
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$rows = DocumentTable::query()->setSelect(['ID', 'NAME'])
				->whereIn('ID', array_values($documentIds))->fetchAll();
			$versions = VersionTable::query()->setSelect(['ID', 'DOCUMENT_ID'])
				->whereIn('ID', array_values($versionIds))->fetchAll();
			if (count($rows) !== count($documentIds) || count($versions) !== count($versionIds))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$documents = [];
			foreach ($rows as $row)
			{
				$documents[(int)$row['ID']] = ['name' => $row['NAME'], 'versionIds' => []];
			}
			$versionDocuments = array_column($versions, 'DOCUMENT_ID', 'ID');
			foreach ($pairs as $pair)
			{
				if ((int)($versionDocuments[$pair['versionId']] ?? 0) !== $pair['documentId'])
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$documents[$pair['documentId']]['versionIds'][$pair['versionId']] = true;
			}

			return (new \Bitrix\Main\Result())->setData(['documents' => $documents]);
		}
		catch (\Throwable)
		{
			return SubmissionService::error('STORAGE_ERROR');
		}
	}

	private static function validExactIds(array $ids): bool
	{
		if (!array_is_list($ids) || $ids === [] || count($ids) > 100)
		{
			return false;
		}
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0 || $id > 2147483647)
			{
				return false;
			}
		}

		return count(array_unique($ids)) === count($ids);
	}

	public function getDocuments(int $userId, GridParams $params, string $search = '', bool $includeTotalCount = true,
		bool $summaryOnly = false)
		: RegistryResult
	{
		try
		{
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			[$filter, $cursor, $direction, $limit] = self::grid($params,
				['ID', 'NAME', 'RESPONSIBLE_ID', 'TAGS']);
			$query = $this->filteredDocuments($filter, $search);
			$count = $includeTotalCount ? (int)(clone $query)->queryCountTotal() : null;
			if ($cursor !== null) { $query->where('ID', $direction === 'ASC' ? '>' : '<', $cursor); }
			$page = $query->setOrder(['ID' => $direction])->setLimit($limit + 1)->fetchAll();
			$more = count($page) > $limit; if ($more) { array_pop($page); }
			$rows = [];
			if ($page !== [])
			{
				$ids = array_map('intval', array_column($page, 'ID'));
				$byId = self::rowsById(DocumentTable::class, $ids);
				foreach ($ids as $id) { $rows[] = $byId[$id]; }
			}

			$result = new RegistryResult();
			if ($summaryOnly) { $result->setCatalogListItems($this->catalogListItems($rows)); }
			else { $result->setDocuments($this->documents($rows)); }

			return $result->setTotalCount($count)
				->setNextCursor($more ? (int)$page[array_key_last($page)]['ID'] : null);
		}
		catch (\InvalidArgumentException|\Bitrix\Main\ArgumentException)
		{
			return SubmissionService::error('INVALID_PAYLOAD');
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	private function filteredDocuments(ConditionTree $filter, string $search): Query
	{
		$query = DocumentTable::query()->setSelect(['ID'])->where($filter);
		if (mb_strlen($search) > 255 || preg_match('//u', $search) !== 1)
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$search = trim($search);
		if ($search !== '')
		{
			$literal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
			$searchFilter = (new ConditionTree())->logic('or')
				->whereLike('NAME', '%' . $literal . '%')
				->where(self::metadataContains('tags', [$search], 20), 1)
			;
			if (preg_match('/^[1-9][0-9]{0,9}$/D', $search) === 1 && (int)$search <= 2147483647)
			{
				$searchFilter->where('ID', (int)$search)
					->where(self::metadataContains('responsibleId', (int)$search, 21), 1)
				;
			}
			$query->where($searchFilter);
		}

		return $query;
	}

	/** Reads one bounded page of exact version metadata under the catalog and form read scope. */
	public function getVersionChoices(
		int $userId,
		int $formId,
		?int $cursor,
		int $limit,
		string $search,
	): RegistryResult
	{
		try
		{
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm()
				|| $formId <= 0 || $formId > 2147483647)
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($limit < 1 || $limit > 100 || ($cursor !== null && ($cursor <= 0 || $cursor > 2147483647))
				|| mb_strlen($search) > 255 || preg_match('//u', $search) !== 1)
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			if (!FormTable::query()->setSelect(['ID'])->where('ID', $formId)->setLimit(1)->fetch())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$query = VersionTable::query()
				->registerRuntimeField(new Reference('DOCUMENT', DocumentTable::class,
					Join::on('this.DOCUMENT_ID', 'ref.ID'), ['join_type' => 'INNER']))
				->setSelect(['ID', 'DOCUMENT_ID', 'NUMBER', 'STATE', 'VALID_FROM', 'VALID_TO',
					'DOCUMENT_NAME' => 'DOCUMENT.NAME', 'DOCUMENT_ARCHIVED' => 'DOCUMENT.ARCHIVED'])
				->setOrder(['ID' => 'ASC'])->setLimit($limit + 1);
			if ($cursor !== null) { $query->where('ID', '>', $cursor); }
			$search = trim($search);
			if ($search !== '')
			{
				if (preg_match('/^[1-9][0-9]{0,9}$/D', $search) === 1 && (int)$search <= 2147483647)
				{
					$query->where('DOCUMENT_ID', (int)$search);
				}
				else
				{
					$literal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
					$query->whereLike('DOCUMENT.NAME', '%' . $literal . '%');
				}
			}
			$rows = $query->fetchAll();
			$more = count($rows) > $limit;
			if ($more) { array_pop($rows); }
			$choices = [];
			$now = time();
			foreach ($rows as $row)
			{
				$choices[] = new CatalogChoice(
					(int)$row['DOCUMENT_ID'], (int)$row['ID'], (int)$row['NUMBER'], $row['DOCUMENT_NAME'],
					$row['STATE'], $row['DOCUMENT_ARCHIVED'] === 'Y',
					$row['VALID_FROM'] === null ? null : SubmissionService::immutableDate($row['VALID_FROM']),
					$row['VALID_TO'] === null ? null : SubmissionService::immutableDate($row['VALID_TO']), $now,
				);
			}

			return (new RegistryResult())->setChoices($choices)
				->setNextCursor($more ? (int)$rows[array_key_last($rows)]['ID'] : null);
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	public function getUsage(int $userId, int $documentId, ?int $cursor, int $limit): RegistryResult
	{
		try
		{
			if ($userId <= 0 || $documentId <= 0 || $documentId > 2147483647
				|| !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($limit < 1 || $limit > 100 || ($cursor !== null && ($cursor <= 0 || $cursor > 2147483647)))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			if (!DocumentTable::getById($documentId)->fetch()) { return SubmissionService::error('NOT_FOUND_OR_DENIED'); }
			$exists = new ExpressionField('LEGAL_USAGE_EXISTS',
				'CASE WHEN EXISTS(SELECT 1 FROM b_crm_legal_usage u WHERE u.SOURCE_ID=%s'
				. ' AND u.DOCUMENT_ID=' . $documentId . ') THEN 1 ELSE 0 END', ['ID']);
			$exists->configureValueType(IntegerField::class);
			$query = SourceTable::query()->registerRuntimeField($exists)->setSelect(['*'])->where('LEGAL_USAGE_EXISTS', 1);
			$count = (int)(clone $query)->queryCountTotal();
			if ($cursor !== null) { $query->where('ID', '>', $cursor); }
			$rows = $query->setOrder(['ID' => 'ASC'])->setLimit($limit + 1)->fetchAll();
			$more = count($rows) > $limit; if ($more) { array_pop($rows); }
			$history = []; $result = [];
			if ($rows !== [])
			{
				$usages = UsageTable::query()
					->registerRuntimeField(new Reference('HISTORY_VERSION', VersionTable::class,
						Join::on('this.VERSION_ID', 'ref.ID')->whereColumn('this.DOCUMENT_ID', 'ref.DOCUMENT_ID'),
						['join_type' => 'INNER']))
					->setSelect(['ID', 'SOURCE_ID', 'VERSION_ID', 'REVISION', 'CHECKED', 'REQUIRED',
						'DATE_START', 'DATE_END', 'FORM_NAME_SNAPSHOT', 'VERSION_NUMBER' => 'HISTORY_VERSION.NUMBER'])
					->whereIn('SOURCE_ID', array_column($rows, 'ID'))->where('DOCUMENT_ID', $documentId)
					->setOrder(['ID' => 'ASC'])->fetchAll();
				foreach ($usages as $usage) { $history[$usage['SOURCE_ID']][] = $usage; }
				$current = FormSourceGateway::getInstance()->readCurrentForms(array_map('intval', array_column($rows, 'FORM_ID')));
				foreach ($rows as $source)
				{
					$versions = []; $intervals = []; $versionNumbers = [];
					foreach ($history[$source['ID']] as $usage)
					{
						$version = (int)$usage['VERSION_ID']; $versions[$version] = $version;
						$versionNumbers[$version] = (int)$usage['VERSION_NUMBER'];
						$intervals[] = ['versionId' => $version, 'revision' => (int)$usage['REVISION'],
							'checked' => $usage['CHECKED'] === 'Y', 'required' => $usage['REQUIRED'] === 'Y',
							'startsAt' => SubmissionService::immutableDate($usage['DATE_START']),
							'endsAt' => $usage['DATE_END'] === null ? null : SubmissionService::immutableDate($usage['DATE_END']),
							'formNameSnapshot' => $usage['FORM_NAME_SNAPSHOT']];
						}
						$form = $current[$source['FORM_ID']];
						$deleted = !$form['exists'] || $source['STATE'] !== 'active';
						$result[] = new FormUsage((int)$source['ID'], (int)$source['FORM_ID'], $documentId,
							$deleted ? $source['NAME_SNAPSHOT'] : $form['name'], $deleted,
							$deleted ? null : $form['url'],
							$form['exists'] ? $source['STATE'] : 'deleted',
							(int)$source['REVISION'], array_values($versions), $intervals, $versionNumbers);
				}
			}

			return (new RegistryResult())->setUsage($result)->setTotalCount($count)
				->setNextCursor($more ? (int)$rows[array_key_last($rows)]['ID'] : null)
			;
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	public function getUsageByForm(int $userId, int $formId): RegistryResult
	{
		try
		{
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm()
				|| $formId <= 0 || $formId > 2147483647)
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$form = FormSourceGateway::getInstance()->readCurrentForms([$formId])[$formId];
			if (!$form['exists']) { return SubmissionService::error('NOT_FOUND_OR_DENIED'); }
			$source = SourceTable::query()->setSelect(['*'])->where('FORM_ID', $formId)->fetch();
			if (!$source) { return (new RegistryResult())->setUsage([])->setTotalCount(0); }
			$revision = (int)$source['REVISION'];
			if ($source['STATE'] !== 'active')
			{
				return (new RegistryResult())->setUsage([])->setTotalCount(0)->setRevision($revision);
			}
			$rows = UsageTable::query()->setSelect(['*'])->where('SOURCE_ID', (int)$source['ID'])
				->whereNull('DATE_END')->setOrder(['DOCUMENT_ID' => 'ASC'])->fetchAll();
			$usage = [];
			foreach ($rows as $row)
			{
				$versionId = (int)$row['VERSION_ID'];
				$interval = ['versionId' => $versionId, 'revision' => (int)$row['REVISION'],
					'checked' => $row['CHECKED'] === 'Y', 'required' => $row['REQUIRED'] === 'Y',
					'startsAt' => SubmissionService::immutableDate($row['DATE_START']), 'endsAt' => null,
					'formNameSnapshot' => $row['FORM_NAME_SNAPSHOT']];
				$usage[] = new FormUsage((int)$source['ID'], $formId, (int)$row['DOCUMENT_ID'],
					$form['name'], false, $form['url'], $source['STATE'], $revision, [$versionId], [$interval]);
			}

			return (new RegistryResult())->setUsage($usage)->setTotalCount(count($usage))->setRevision($revision);
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	public function getFormCounts(int $userId, array $documentIds): RegistryResult
	{
		try
		{
			if ($userId <= 0 || !RegistryAccess::forUser($userId)->canReadForm())
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if (!array_is_list($documentIds) || count($documentIds) > 1000)
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			$ids = [];
			foreach ($documentIds as $id)
			{
				if (!is_int($id) || $id <= 0 || $id > 2147483647)
				{
					return SubmissionService::error('INVALID_PAYLOAD');
				}
				$ids[$id] = $id;
			}
			$counts = array_fill_keys(array_values($ids), 0);
			if ($ids === []) { return (new RegistryResult())->setFormCounts($counts); }
			$connection = Application::getConnection();
			foreach (array_chunk(array_values($ids), 300) as $chunk)
			{
				$sql = 'SELECT u.DOCUMENT_ID AS document_id, COUNT(DISTINCT s.FORM_ID) AS form_count'
					. ' FROM ' . UsageTable::getTableName() . ' u'
					. ' INNER JOIN ' . SourceTable::getTableName() . ' s ON s.ID = u.SOURCE_ID'
					. ' WHERE u.DOCUMENT_ID IN (' . implode(',', $chunk) . ')'
					. ' GROUP BY u.DOCUMENT_ID';
				foreach ($connection->query($sql)->fetchAll() as $row)
				{
				$row = array_change_key_case($row, CASE_UPPER);
				$counts[(int)$row['DOCUMENT_ID']] = (int)$row['FORM_COUNT'];
				}
			}

			return (new RegistryResult())->setFormCounts($counts);
		}
		catch (\Throwable) { return SubmissionService::error('STORAGE_ERROR'); }
	}

	/** Full version histories are batch loaded, without a separate relation paging contract. */
	private function documents(array $rows): array
	{
		if ($rows === []) { return []; }
		$versions = VersionTable::getList(['filter' => ['@DOCUMENT_ID' => array_column($rows, 'ID')],
			'order' => ['NUMBER' => 'ASC', 'ID' => 'ASC']])->fetchAll();
		$grouped = [];
		foreach ($versions as $version) { $grouped[$version['DOCUMENT_ID']][] = CatalogRepository::mapVersion($version); }
		$result = [];
		foreach ($rows as $row)
		{
			$result[] = new CatalogDocument((int)$row['ID'], $row['NAME'], $row['ARCHIVED'] === 'Y',
				$row['ORIGIN_MODULE'], $row['ORIGIN_ID'] === null ? null : (int)$row['ORIGIN_ID'],
				SubmissionService::immutableDate($row['CREATED_AT']), (int)$row['CREATED_BY'],
				$grouped[$row['ID']] ?? [], self::documentMetadata($row['METADATA']), (int)$row['REVISION']);
		}

		return $result;
	}

	/** Returns one row per document without loading version content or the full history. */
	private function catalogListItems(array $rows): array
	{
		if ($rows === []) { return []; }
		$ids = implode(',', array_map('intval', array_column($rows, 'ID')));
		$versions = Application::getConnection()->query(
			'SELECT summary.DOCUMENT_ID, latest.ID AS LATEST_ID, latest.NUMBER AS LATEST_NUMBER, '
			. 'latest.STATE AS LATEST_STATE, published.ID AS CURRENT_ID '
			. 'FROM (SELECT DOCUMENT_ID, MAX(NUMBER) AS LATEST_NUMBER, '
			. "MAX(CASE WHEN STATE = 'published' THEN NUMBER ELSE NULL END) AS CURRENT_NUMBER "
			. 'FROM b_crm_legal_version WHERE DOCUMENT_ID IN (' . $ids . ') GROUP BY DOCUMENT_ID) summary '
			. 'INNER JOIN b_crm_legal_version latest ON latest.DOCUMENT_ID = summary.DOCUMENT_ID '
			. 'AND latest.NUMBER = summary.LATEST_NUMBER '
			. 'LEFT JOIN b_crm_legal_version published ON published.DOCUMENT_ID = summary.DOCUMENT_ID '
			. 'AND published.NUMBER = summary.CURRENT_NUMBER'
		)->fetchAll();
		$byDocument = [];
		foreach ($versions as $version)
		{
			$version = array_change_key_case($version, CASE_UPPER);
			$byDocument[(int)$version['DOCUMENT_ID']] = $version;
		}
		$result = [];
		foreach ($rows as $row)
		{
			$version = $byDocument[(int)$row['ID']] ?? null;
			$metadata = self::documentMetadata($row['METADATA']);
			$result[] = new CatalogListItem((int)$row['ID'], $row['NAME'],
				$row['ARCHIVED'] === 'Y' ? 'archived' : ($version['LATEST_STATE'] ?? 'draft'),
				$version === null ? null : (int)$version['LATEST_ID'],
				$version === null ? null : (int)$version['LATEST_NUMBER'],
				$version === null || $version['CURRENT_ID'] === null ? null : (int)$version['CURRENT_ID'],
				$metadata?->responsibleId, $metadata?->tags ?? []);
		}

		return $result;
	}

	/** Both access paths use the same materialized native subject ACL before counting or paging. */
	private function factScope(RegistryAccess $access, Query $query, bool $count = false, bool $export = false): Query
	{
		$relation = $this->allowedSubjects($access, $query, $export);
		if ($count) { return $query->whereIn('SUBJECT_ID', new SqlExpression($relation)); }
		// CASE keeps membership scalar: the optimizer can stop an ordered Fact scan at the page limit.
		$membership = new ExpressionField('LEGAL_FACT_ALLOWED',
			'CASE WHEN %s IN (' . str_replace('%', '%%', $relation) . ') THEN 1 ELSE 0 END', ['SUBJECT_ID']);
		$membership->configureValueType(IntegerField::class);

		return $query->registerRuntimeField($membership)->where('LEGAL_FACT_ALLOWED', 1);
	}

	private function allowedSubjects(RegistryAccess $access, Query $query, bool $export = false): string
	{
		$subjects = $access->applySubjectReadScope(SubjectTable::query()->setSelect(['ID']), 'ID');
		if ($export)
		{
			$subjects = $access->applySubjectExportScope($subjects, 'ID');
		}
		$subjects->setGroup(['ID']);
		// GROUP BY makes the portable derived relation materializable instead of moving ACL into each Fact row.
		$helper = $query->getEntity()->getConnection()->getSqlHelper();
		$id = $helper->quote('ID'); $alias = $helper->quote('legal_read_subjects');

		return 'SELECT ' . $alias . '.' . $id . ' FROM (' . $subjects->getQuery() . ') ' . $alias;
	}

	/** Rebuild a small allowlisted filter; caller ConditionTree SQL, expressions and selects are never executed. */
	public static function grid(GridParams $params, array $allowed): array
	{
		$limit = $params->getLimit(); $sort = $params->getSort() ?? ['ID' => 'ASC'];
		if ($limit < 1 || $limit > 100 || $params->getOffset() !== 0 || $params->getSelect() !== null
			|| count($sort) !== 1 || !isset($sort['ID']) || !in_array($sort['ID'], ['ASC', 'DESC'], true))
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$filter = new ConditionTree(); $cursor = null; $tree = $params->getFilter();
		if ($tree !== null)
		{
			if ($tree->logic() !== 'and' || (new \ReflectionProperty($tree, 'isNegative'))->getValue($tree)
				|| count($tree->getConditions()) > 20) { throw new \InvalidArgumentException('INVALID_PAYLOAD'); }
			foreach ($tree->getConditions() as $condition)
			{
				if (!$condition instanceof Condition || !in_array($condition->getColumn(), $allowed, true))
				{
					throw new \InvalidArgumentException('INVALID_PAYLOAD');
				}
				$field = $condition->getColumn(); $op = $condition->getOperator(); $value = $condition->getValue();
				if ($field === 'NAME' || $field === 'TAGS')
				{
					if ($op !== '=' || !is_string($value) || trim($value) === ''
						|| mb_strlen($value) > ($field === 'NAME' ? 255 : 4096)
						|| preg_match('//u', $value) !== 1)
					{
						throw new \InvalidArgumentException('INVALID_PAYLOAD');
					}
					if ($field === 'NAME')
					{
						$literal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
						$filter->whereLike('NAME', '%' . $literal . '%');
					}
					else
					{
						$filter->where(self::metadataContains('tags', [$value], count($filter->getConditions())), 1);
					}
					continue;
				}
				if (!in_array($op, ['=', '>', '<'], true)
					|| !is_int($value) || $value <= 0 || $value > 2147483647)
				{
					throw new \InvalidArgumentException('INVALID_PAYLOAD');
				}
				if ($field === 'RESPONSIBLE_ID')
				{
					if ($op !== '=') { throw new \InvalidArgumentException('INVALID_PAYLOAD'); }
					$filter->where(self::metadataContains('responsibleId', $value,
						count($filter->getConditions())), 1);
					continue;
				}
				if ($field === 'ID' && $op !== '=')
				{
					if ($cursor !== null || $op !== ($sort['ID'] === 'ASC' ? '>' : '<'))
					{
						throw new \InvalidArgumentException('INVALID_PAYLOAD');
					}
					$cursor = $value;
				}
				elseif ($op !== '=') { throw new \InvalidArgumentException('INVALID_PAYLOAD'); }
				else { $filter->where($field, $value); }
			}
		}

		return [$filter, $cursor, $sort['ID'], $limit];
	}

	private static function metadataContains(string $key, int|array $value, int $index): ExpressionField
	{
		$json = json_encode([$key => $value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		$connection = Application::getConnection();
		$literal = str_replace('%', '%%', $connection->getSqlHelper()->forSql($json));
		$mysqlPattern = $key === 'tags'
			? '(^|[,{])"tags":\\[("([^"\\\\]|\\\\.)*",)*'
				. preg_quote(json_encode($value[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . '(,|])'
			: '(^|[,{])"responsibleId":' . $value . '[,}]';
		$mysqlLiteral = str_replace('%', '%%', $connection->getSqlHelper()->forSql($mysqlPattern));
		$expression = match ($connection->getType())
		{
			'mysql' => "CASE WHEN %s REGEXP '{$mysqlLiteral}' THEN 1 ELSE 0 END",
			'pgsql' => "CASE WHEN (%s)::jsonb @> '{$literal}'::jsonb THEN 1 ELSE 0 END",
			default => throw new \RuntimeException('Unsupported registry search database.'),
		};

		return (new ExpressionField('LEGAL_CATALOG_METADATA_' . $index, $expression, ['METADATA']))
			->configureValueType(IntegerField::class);
	}

	private static function documentMetadata(?string $json): ?CatalogMetadata
	{
		if ($json === null) { return null; }
		$data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

		return new CatalogMetadata($data['legalEntityId'] ?? null, $data['purpose'] ?? null,
			$data['tags'] ?? [], $data['responsibleId'] ?? null);
	}

	private function hydrate(array $rows): array
	{
		if ($rows === []) { return []; }
		$submissions = self::rowsById(SubmissionTable::class, array_column($rows, 'SUBMISSION_ID'));
		$sources = self::rowsById(SourceTable::class, array_column($submissions, 'SOURCE_ID'));
		$versions = self::rowsById(VersionTable::class, array_column($rows, 'VERSION_ID'));
		$subjects = self::rowsById(SubjectTable::class, array_column($rows, 'SUBJECT_ID'));
		$roots = []; foreach ($subjects as $s) { $roots[] = (int)($s['CANONICAL_ID'] ?? $s['ID']); }
		$ids = array_map('intval', array_column($rows, 'ID'));
		$roots = array_unique($roots);
		$aliases = SubjectTable::query()->setSelect(['ID', 'CANONICAL_ID'])->where(
			(new ConditionTree())->logic('or')->whereIn('ID', $roots)->whereIn('CANONICAL_ID', $roots))->fetchAll();
		$rootByAlias = [];
		foreach ($aliases as $alias)
		{
			$rootByAlias[(int)$alias['ID']] = (int)($alias['CANONICAL_ID'] ?? $alias['ID']);
		}
		$byFact = []; $byRoot = [];
		foreach (EventTable::query()->setSelect(['*'])->whereIn('FACT_ID', $ids)->fetchAll() as $event)
		{
			$byFact[$event['FACT_ID']][] = $event;
		}
		if ($rootByAlias !== [])
		{
			foreach (EventTable::query()->setSelect(['*'])->whereNull('FACT_ID')
				->whereIn('SUBJECT_ID', array_keys($rootByAlias))->fetchAll() as $event)
			{
				$byRoot[$rootByAlias[(int)$event['SUBJECT_ID']]][] = $event;
			}
		}
		$result = [];
		foreach ($rows as $row)
		{
			$submission = $submissions[$row['SUBMISSION_ID']]; $subject = $subjects[$row['SUBJECT_ID']];
			$root = (int)($subject['CANONICAL_ID'] ?? $subject['ID']);
			$audit = array_merge($byFact[$row['ID']] ?? [], $byRoot[$root] ?? []);
			usort($audit, static fn(array $a, array $b): int => (int)$a['ID'] <=> (int)$b['ID']);
			$result[] = SubmissionService::hydrateFact($row, $submission, ['source' => $sources[$submission['SOURCE_ID']],
				'version' => $versions[$row['VERSION_ID']], 'events' => $audit]);
		}

		return $result;
	}

	public static function rowsById(string $model, array $ids): array
	{
		if ($ids === []) { return []; }

		return array_column($model::getList(['filter' => ['@ID' => array_unique($ids)]])->fetchAll(), null, 'ID');
	}
}
