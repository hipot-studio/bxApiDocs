<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\LegalRegistry;

use Bitrix\Crm\V2\Internal\Access\LegalRegistry\RegistryAccess;
use Bitrix\Crm\V2\Internal\Repository\LegalRegistry\ReadRepository;
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\ExportScope;
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\ExportManifest;
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\FeatureGate;
use Bitrix\Crm\V2\Internal\Service\LegalRegistry\SubmissionService;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\RegistryResult;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\CatalogMetadata;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\DraftSettings;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\ExpiryRule;
use Bitrix\Main\Result;

final class ExportProvider
{
	/**
	 * Counts the current readable and exportable scope without loading evidence or creating a job.
	 *
	 * @param int $userId
	 * @param array $settings
	 * @return RegistryResult
	 */
	public function preview(int $userId, array $settings): RegistryResult
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}
		try
		{
			$access = RegistryAccess::forUser($userId);
			if (!$access->canReadForm()
				|| (($settings['list'] ?? null) === 'catalog' && !$access->canExportCatalog()))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if (($settings['list'] ?? null) === 'catalog')
			{
				$schemaAccess = (new CatalogProvider())->getSchemaAccess($userId);
				if (!$schemaAccess->isSuccess())
				{
					return $schemaAccess;
				}
			}
			$settings = ExportScope::normalize($settings);
			$count = (new ReadRepository())->getExportCount($access, $settings);
			if ($settings['scope'] === 'selected' && $count !== count($settings['selectedIds']))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}

			return (new RegistryResult())->setTotalCount($count);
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

	/**
	 * Materializes the authorized ID scope and requires confirmation of its exact count.
	 *
	 * @param int $userId
	 * @param array $settings
	 * @param int $expectedCount
	 * @return Result
	 */
	public function start(int $userId, array $settings, int $expectedCount): Result
	{
		$manifest = null;
		try
		{
			$admission = $this->admit($userId, $settings);
			if (!$admission->isSuccess())
			{
				return $admission;
			}
			if ($expectedCount < 0)
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			$settings = ExportScope::normalize($settings);
			$access = RegistryAccess::forUser($userId);
			$repository = new ReadRepository();
			$manifest = ExportManifest::materialize($repository->getExportIds($access, $settings));
			$count = $manifest->getCount();
			if ($count === 0
				|| ($settings['scope'] === 'selected' && $count !== count($settings['selectedIds'])))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($count !== $expectedCount)
			{
				return (new Result())->setData(['confirmationRequired' => true, 'count' => $count]);
			}
			$admission = $this->admit($userId, $settings);
			if (!$admission->isSuccess())
			{
				return $admission;
			}
			if (!$manifest->validate(fn(array $ids): bool => $repository->canExportIds(
				RegistryAccess::forUser($userId), $settings['list'], $ids,
			)))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$job = $manifest->accept($userId, $settings);

			return (new Result())->setData(['confirmationRequired' => false, 'count' => $count, 'job' => $job]);
		}
		catch (\InvalidArgumentException|\Bitrix\Main\ArgumentException)
		{
			return SubmissionService::error('INVALID_PAYLOAD');
		}
		catch (\Throwable)
		{
			return SubmissionService::error('STORAGE_ERROR');
		}
		finally
		{
			$manifest?->close();
		}
	}

	/**
	 * Revalidates the owner, server expiry, schema and every finite manifest ID.
	 *
	 * @param int $userId
	 * @param array $job Opaque ID and token.
	 * @return Result
	 */
	public function validateJob(int $userId, array $job): Result
	{
		return $this->job($userId, $job);
	}

	/**
	 * Returns bounded ordinal/ID records after fresh authorization of the requested batch.
	 *
	 * @param int $userId
	 * @param array $job Opaque ID and token.
	 * @param int $cursor Number of records already read.
	 * @param int $limit Batch size from 1 to 300.
	 * @return Result
	 */
	public function readBatch(int $userId, array $job, int $cursor = 0, int $limit = 100): Result
	{
		return $this->job($userId, $job, 'read', $cursor, $limit);
	}

	/**
	 * Removes the authenticated job and its owned temporary files.
	 *
	 * @param int $userId
	 * @param array $job Opaque ID and token.
	 * @return Result
	 */
	public function cleanup(int $userId, array $job): Result
	{
		return $this->job($userId, $job, 'cleanup');
	}

	/**
	 * Returns the private data locator to the server adapter after metadata admission.
	 *
	 * @param int $userId
	 * @param array $job Server-owned handle, never request parameters.
	 * @param bool $initialize Creates the owned data file once.
	 * @return Result
	 */
	public function getAdapterState(int $userId, array $job, bool $initialize = false): Result
	{
		return $this->job($userId, $job, $initialize ? 'initialize' : 'adapter');
	}

	/**
	 * Reads current values for one finite ordinal batch, without reapplying mutable filters.
	 *
	 * @param int $userId
	 * @param array $job Server-owned handle.
	 * @param int $cursor Number of already written records.
	 * @param int $limit Maximum batch size, 1..100.
	 * @return Result
	 */
	public function readValues(int $userId, array $job, int $cursor = 0, int $limit = 100): Result
	{
		return $this->job($userId, $job, 'values', $cursor, $limit);
	}

	/**
	 * Appends one complete batch after fresh authorization of its fixed membership.
	 *
	 * @param int $userId
	 * @param array $job Server-owned handle.
	 * @param string $bytes Fully serialized batch.
	 * @param int $cursor Last ordinal in the batch.
	 * @return Result
	 */
	public function appendData(int $userId, array $job, string $bytes, int $cursor): Result
	{
		return $this->job($userId, $job, 'append', $cursor, bytes: $bytes);
	}

	private function job(
		int $userId,
		array $job,
		string $action = 'validate',
		int $cursor = 0,
		int $limit = 100,
		string $bytes = '',
	): Result
	{
		$manifest = null;
		try
		{
			$manifest = ExportManifest::open($userId, $job);
			if ($manifest->isExpired())
			{
				$manifest->delete();

				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$settings = $manifest->getSettings();
			$admission = $this->admit($userId, $settings);
			if (!$admission->isSuccess())
			{
				$manifest->delete();

				return $admission;
			}
			if (ExportScope::normalize($settings) !== $settings)
			{
				$manifest->delete();

				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($action === 'validate' && !$manifest->validate(fn(array $ids): bool => (new ReadRepository())
				->canExportIds(RegistryAccess::forUser($userId), $settings['list'], $ids)))
			{
				$manifest->delete();

				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			if ($action === 'cleanup')
			{
				if (!$manifest->delete())
				{
					return SubmissionService::error('STORAGE_ERROR');
				}

				return new Result();
			}
			if (in_array($action, ['read', 'values'], true)
				&& ($cursor < 0 || $cursor > $manifest->getCount()
					|| $limit < 1 || $limit > ($action === 'values' ? 100 : 300)))
			{
				return SubmissionService::error('INVALID_PAYLOAD');
			}
			if ($action === 'adapter' || $action === 'initialize')
			{
				return (new Result())->setData($manifest->getAdapterState($action === 'initialize'));
			}
			if ($action === 'append')
			{
				$state = $manifest->getAdapterState();
				$length = $cursor - $state['cursor'];
				if ($length < 1 || $length > 100 || $cursor > $manifest->getCount())
				{
					throw new \RuntimeException('STORAGE_ERROR');
				}
				$batch = $manifest->readBatch($state['cursor'], $length);
				$admission = $this->validateBatch($manifest, $userId, $settings, $batch['records']);
				if (!$admission->isSuccess())
				{
					return $admission;
				}
				$manifest->appendData($bytes, $cursor);

				return $this->validateBatch($manifest, $userId, $settings, $batch['records']);
			}
			if ($action === 'read' || $action === 'values')
			{
				$batch = $manifest->readBatch($cursor, $limit);
				$admission = $this->validateBatch($manifest, $userId, $settings, $batch['records']);
				if (!$admission->isSuccess())
				{
					return $admission;
				}
				if ($action === 'values')
				{
					$rows = $this->values($userId, $settings, $batch['records']);
					if (!$rows->isSuccess())
					{
						$manifest->delete();

						return $rows;
					}
					$batch += $rows->getData() + ['fields' => $settings['fields']];
				}
				$admission = $this->validateBatch($manifest, $userId, $settings, $batch['records']);
				if (!$admission->isSuccess())
				{
					return $admission;
				}

				return (new Result())->setData($batch);
			}
			$admission = $this->validateBatch($manifest, $userId, $settings, []);

			return $admission->isSuccess() ? (new Result())->setData($manifest->getDescription()) : $admission;
		}
		catch (\Throwable $exception)
		{
			$manifest?->delete();
			$code = $exception instanceof \RuntimeException && $exception->getMessage() === 'NOT_FOUND_OR_DENIED'
				? 'NOT_FOUND_OR_DENIED' : 'STORAGE_ERROR';

			return SubmissionService::error($code);
		}
		finally
		{
			$manifest?->close();
		}
	}

	private function validateBatch(ExportManifest $manifest, int $userId, array $settings, array $records): Result
	{
		$admission = $this->admit($userId, $settings);
		if (!$admission->isSuccess())
		{
			$manifest->delete();

			return $admission;
		}
		if ($manifest->isExpired() || ($records !== [] && !(new ReadRepository())->canExportIds(
			RegistryAccess::forUser($userId), $settings['list'], array_column($records, 'id'),
		)))
		{
			$manifest->delete();

			return SubmissionService::error('NOT_FOUND_OR_DENIED');
		}

		return new Result();
	}

	private function admit(int $userId, array $settings): Result
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}
		$access = RegistryAccess::forUser($userId);
		if (!$access->canReadForm()
			|| (($settings['list'] ?? null) === 'catalog' && !$access->canExportCatalog()))
		{
			return SubmissionService::error('NOT_FOUND_OR_DENIED');
		}

		return ($settings['list'] ?? null) === 'catalog'
			? (new CatalogProvider())->getSchemaAccess($userId) : new Result();
	}

	private function values(int $userId, array $settings, array $records): Result
	{
		if ($records === [])
		{
			return (new Result())->setData(['rows' => []]);
		}
		$ids = array_column($records, 'id');
		$catalog = new CatalogProvider();
		$rows = [];
		if ($settings['list'] === 'registry')
		{
			$provider = new RegistryProvider();
			$metadata = $provider->getReadMetadata($userId, $ids);
			$factsResult = $provider->getByIds($userId, $ids);
			if (!$factsResult->isSuccess())
			{
				return $factsResult;
			}
			$facts = [];
			$documentPairs = [];
			foreach ($factsResult->getFacts() as $fact)
			{
				$facts[$fact->id] = $fact;
				$documentPairs[] = ['documentId' => $fact->documentId, 'versionId' => $fact->versionId];
			}
			if (count($facts) !== count($ids))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$documentsResult = $catalog->getDocumentMetadataByPairs($userId, $documentPairs);
			if (!$documentsResult->isSuccess())
			{
				return $documentsResult;
			}
			$documents = $documentsResult->getData()['documents'];
			foreach ($ids as $id)
			{
				$fact = $facts[$id] ?? null;
				if ($fact === null)
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				if (!isset($metadata[$fact->id]))
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$document = $documents[$fact->documentId] ?? null;
				if ($document === null)
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				if (!isset($document['versionIds'][$fact->versionId]))
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$row = get_object_vars($fact);
				$row['subject'] = ['typeId' => $fact->originalSubject->entityTypeId,
					'id' => $fact->originalSubject->entityId];
				if ($metadata[$fact->id]['subjectReadable'])
				{
					$url = \Bitrix\Crm\Service\Container::getInstance()->getRouter()->getItemDetailUrl(
						$fact->originalSubject->entityTypeId, $fact->originalSubject->entityId,
					)?->getUri();
					if ($url !== null)
					{
						$row['subject']['url'] = $url;
					}
				}
				$row['document'] = ['id' => $fact->documentId, 'name' => $document['name']];
				$row['version'] = ['id' => $fact->versionId, 'number' => $fact->versionNumber];
				$path = \Bitrix\Crm\WebForm\Manager::getUrl();
				if (is_string($path) && str_starts_with($path, '/') && !str_starts_with($path, '//'))
				{
					$url = (string)(new \Bitrix\Main\Web\Uri($path))->addParams([
						'legal_document' => 'card', 'documentId' => $fact->documentId, 'versionId' => $fact->versionId,
					]);
					$row['document']['url'] = $url;
					$row['version']['url'] = $url;
				}
				$row['source'] = ['id' => $fact->sourceId, 'formId' => $fact->formId,
					'submissionId' => $fact->submissionId, 'name' => $fact->sourceName,
					'state' => $metadata[$fact->id]['sourceState']];
				if ($metadata[$fact->id]['sourceUrl'] !== null)
				{
					$row['source']['url'] = $metadata[$fact->id]['sourceUrl'];
				}
				$row['context'] = 'crm_form';
				$rows[$fact->id] = $row;
			}
		}
		else
		{
			$counts = (new UsageProvider())->getCountByDocuments($userId, $ids);
			if (!$counts->isSuccess())
			{
				return $counts;
			}
			$projection = $catalog->getExportProjection($userId, $ids, $settings['fields']);
			if (!$projection->isSuccess())
			{
				return $projection;
			}
			$documents = $projection->getData()['documents'];
			$summaries = $projection->getData()['summaries'];
			$versions = $projection->getData()['versions'];
			foreach ($ids as $id)
			{
				$document = $documents[$id] ?? null;
				if ($document === null)
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$summary = $summaries[$id] ?? null;
				$version = $summary === null ? [] : ($versions[(int)$summary['LATEST_ID']] ?? []);
				$metadata = null;
				if (isset($document['METADATA']))
				{
					$data = json_decode($document['METADATA'], true, 512, JSON_THROW_ON_ERROR);
					$metadata = new CatalogMetadata($data['legalEntityId'] ?? null, $data['purpose'] ?? null,
						$data['tags'] ?? [], $data['responsibleId'] ?? null);
				}
				$draft = null;
				if (isset($version['DRAFT_SETTINGS']))
				{
					$data = json_decode($version['DRAFT_SETTINGS'], true, 512, JSON_THROW_ON_ERROR);
					$draft = new DraftSettings($data['type'], $data['provider'] ?? null, $data['html'],
						$data['templateFields'] ?? []);
				}
				$rule = null;
				if (isset($version['EXPIRY_RULE']))
				{
					$data = json_decode($version['EXPIRY_RULE'], true, 512, JSON_THROW_ON_ERROR);
					$rule = new ExpiryRule($data['kind'], $data['unit'] ?? null, $data['amount'] ?? null,
						$data['date'] ?? null);
				}
				$rows[$id] = [
					'name' => $document['NAME'] ?? '', 'type' => $draft?->type ?? 'C',
					'provider' => $draft?->provider, 'text' => $version['TEMPLATE'] ?? '',
					'html' => $draft?->html ?? false, 'label' => $version['LABEL'] ?? '',
					'url' => $version['DISPLAY_URL'] ?? null,
					'templateFields' => $draft?->templateFields ?? [],
					'legalEntityId' => $metadata?->legalEntityId,
					'languageId' => $version['LANGUAGE_ID'] ?? null, 'purpose' => $metadata?->purpose,
					'expiryRule' => $rule?->kind ?? 'none',
					'validFrom' => self::exportDate($version['VALID_FROM'] ?? null),
					'validTo' => self::exportDate($version['VALID_TO'] ?? null),
					'expiryPeriodUnit' => $rule?->unit, 'expiryPeriodAmount' => $rule?->amount,
					'expiryDate' => $rule?->date, 'tags' => $metadata?->tags ?? [],
					'responsibleId' => $metadata?->responsibleId,
					'documentId' => $id,
					'versionId' => $summary === null ? null : (int)$summary['LATEST_ID'],
					'versionNumber' => $summary === null ? null : (int)$summary['LATEST_NUMBER'],
					'currentVersionId' => $summary === null || $summary['CURRENT_ID'] === null
						? null : (int)$summary['CURRENT_ID'],
					'status' => ($document['ARCHIVED'] ?? null) === 'Y'
						? 'archived' : ($summary['LATEST_STATE'] ?? 'draft'),
					'permittedFormsCount' => $counts->getFormCounts()[$id] ?? 0,
				];
			}
		}
		$ordered = [];
		foreach ($records as $record)
		{
			if (!isset($rows[$record['id']]))
			{
				return SubmissionService::error('NOT_FOUND_OR_DENIED');
			}
			$row = [];
			foreach ($settings['fields'] as $field)
			{
				if (!array_key_exists($field, $rows[$record['id']]))
				{
					return SubmissionService::error('NOT_FOUND_OR_DENIED');
				}
				$row[$field] = self::exportValue($rows[$record['id']][$field]);
			}
			$ordered[] = $row;
		}

		return (new Result())->setData(['rows' => $ordered]);
	}

	private static function exportDate(?\Bitrix\Main\Type\DateTime $date): ?\DateTimeImmutable
	{
		return $date === null ? null : SubmissionService::immutableDate($date);
	}

	private static function exportValue(mixed $value): mixed
	{
		if ($value instanceof \Bitrix\Crm\V2\Public\Entity\LegalRegistry\SubjectReference)
		{
			return ['typeId' => $value->entityTypeId, 'id' => $value->entityId];
		}
		if ($value instanceof \DateTimeInterface)
		{
			return $value->format(DATE_ATOM);
		}
		if (is_object($value))
		{
			$value = get_object_vars($value);
		}
		if (is_array($value))
		{
			return array_map(self::exportValue(...), $value);
		}

		return $value;
	}
}
