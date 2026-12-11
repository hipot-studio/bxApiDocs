<?php

declare(strict_types=1);

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\Fact;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\CatalogProvider;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\ExportProvider;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\RegistryProvider;
use Bitrix\Crm\WebForm\Manager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Main\Web\Uri;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CrmLegalDocumentRegistryComponent extends CBitrixComponent
{
	private const GRID_ID = 'CRM_LEGAL_DOCUMENT_REGISTRY';
	private const COLUMN_IDS = [
		'ID', 'SUBJECT', 'DOCUMENT', 'VERSION', 'CONTEXT', 'RECEIVED', 'EXPIRES', 'STATUS', 'SOURCE',
	];

	public function executeComponent(): void
	{
		Loc::loadMessages(__FILE__);
		$this->arResult = ['CAN_READ' => false];
		$mode = $this->arParams['MODE'] ?? 'list';
		if (!Loader::includeModule('crm') || !in_array($mode, ['list', 'fact'], true))
		{
			$this->IncludeComponentTemplate();
			return;
		}
		if ($mode === 'fact')
		{
			$this->prepareFact();
			$this->IncludeComponentTemplate();
			return;
		}
		try
		{
			$fields = $this->filterFields();
			$filter = (new Options(self::GRID_ID))->getFilter($fields);
			$scope = $this->filterScope($filter);
			$cursor = $this->request->get('clear_nav') === 'Y' ? null : $this->request->getQuery('cursor');
			$cursor = $cursor === null ? null : self::positiveId($cursor);
			$userId = $this->currentUserId();
			$provider = new RegistryProvider();
			$result = $provider->getFilteredList($userId, $scope, $cursor, 50);
			if ($result->isSuccess())
			{
				$rows = $this->project($provider, $userId, $result->getFacts());
				$columns = [];
				foreach (self::COLUMN_IDS as $id)
				{
					$columns[] = ['id' => $id, 'name' => Loc::getMessage('CRM_LEGAL_REGISTRY_' . $id),
						'default' => true];
				}
				$this->arResult = [
					'CAN_READ' => true,
					'EXPORT' => $this->prepareExport($userId, $scope, $columns),
					'GRID_ID' => self::GRID_ID,
					'FILTER' => $fields,
					'COLUMNS' => $columns,
					'ROWS' => $rows,
					'TOTAL_COUNT' => $result->getTotalCount(),
					'NEXT_URL' => $this->nextUrl($result->getNextCursor()),
				];
			}
		}
		catch (\Throwable)
		{
			$this->arResult = ['CAN_READ' => false];
		}
		$this->IncludeComponentTemplate();
	}

	private function prepareExport(int $userId, array $scope, array $columns): ?array
	{
		try
		{
			$permissions = Container::getInstance()->getUserPermissions($userId);
			if (
				!$permissions->isAdmin()
				&& !$permissions->entityType()->canExportItems(CCrmOwnerType::Lead)
				&& !$permissions->entityType()->canExportItems(CCrmOwnerType::Contact)
			)
			{
				return null;
			}

			$fieldMap = array_combine(self::COLUMN_IDS, [
				'id', 'subject', 'document', 'version', 'context', 'acceptedAt', 'expiresAt', 'status', 'source',
			]);
			$preview = (new ExportProvider())->preview($userId, [
				'list' => 'registry', 'scope' => 'filter', 'filters' => $scope, 'selectedIds' => [],
				'fieldMode' => 'visible', 'fields' => array_values($fieldMap), 'format' => 'csv',
				'order' => ['id' => 'ASC'],
			]);
			if (!$preview->isSuccess() || !Loader::includeModule('ui'))
			{
				return null;
			}
			$triggerId = 'crm-legal-registry-export';
			$button = new \Bitrix\UI\Buttons\Button([
				'id' => $triggerId,
				'text' => Loc::getMessage('CRM_LEGAL_REGISTRY_EXPORT'),
				'color' => \Bitrix\UI\Buttons\Color::LIGHT_BORDER,
			]);
			$button->addAttribute('id', $triggerId);
			\Bitrix\UI\Toolbar\Facade\Toolbar::addButton($button, \Bitrix\UI\Toolbar\ButtonLocation::AFTER_TITLE);

			return [
				'triggerId' => $triggerId, 'gridId' => self::GRID_ID, 'filters' => $scope,
				'columns' => $fieldMap,
				'fields' => array_combine(array_values($fieldMap), array_column($columns, 'name')),
			];
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function prepareFact(): void
	{
		try
		{
			$factId = self::positiveId($this->arParams['FACT_ID'] ?? null);
			$result = (new RegistryProvider())->getById($this->currentUserId(), $factId);
			if ($result->isSuccess() && ($result->getFacts()[0] ?? null)?->id === $factId)
			{
				$this->arResult = ['CAN_READ' => true, 'MODE' => 'fact', 'FACT_ID' => $factId];
			}
		}
		catch (\Throwable)
		{
			$this->arResult = ['CAN_READ' => false];
		}
	}

	private function filterFields(): array
	{
		$fields = [];
		foreach (['SUBJECT', 'DOCUMENT', 'VERSION', 'STATUS', 'CONTEXT', 'RECEIVED', 'SOURCE'] as $id)
		{
			$field = ['id' => $id, 'name' => Loc::getMessage('CRM_LEGAL_REGISTRY_' . $id), 'default' => true];
			if ($id === 'STATUS' || $id === 'CONTEXT')
			{
				$field['type'] = 'list';
				$field['items'] = $id === 'CONTEXT'
					? ['crm_form' => Loc::getMessage('CRM_LEGAL_REGISTRY_CRM_FORM')]
					: [
						'accepted' => Loc::getMessage('CRM_LEGAL_REGISTRY_ACCEPTED'),
						'expired' => Loc::getMessage('CRM_LEGAL_REGISTRY_EXPIRED'),
						'revoked' => Loc::getMessage('CRM_LEGAL_REGISTRY_REVOKED'),
					];
			}
			elseif ($id === 'RECEIVED')
			{
				$field['type'] = 'date';
			}
			else
			{
				$field['type'] = 'string';
			}
			$fields[] = $field;
		}

		return $fields;
	}

	private function filterScope(array $filter): array
	{
		$scope = [];
		foreach (['SUBJECT' => 'subjectId', 'DOCUMENT' => 'documentId', 'VERSION' => 'versionId',
			'SOURCE' => 'formId'] as $field => $key)
		{
			if (isset($filter[$field]) && $filter[$field] !== '')
			{
				$scope[$key] = self::positiveId($filter[$field]);
			}
		}
		foreach (['STATUS' => 'status', 'CONTEXT' => 'context'] as $field => $key)
		{
			if (isset($filter[$field]) && $filter[$field] !== '')
			{
				$scope[$key] = $filter[$field];
			}
		}
		foreach (['RECEIVED_from' => 'dateFrom', 'RECEIVED_to' => 'dateTo'] as $field => $key)
		{
			if (isset($filter[$field]) && $filter[$field] !== '')
			{
				if (!is_string($filter[$field]))
				{
					throw new \InvalidArgumentException('Invalid date filter.');
				}
				$date = DateTime::createFromUserTime($filter[$field]);
				if ($key === 'dateTo')
				{
					$date->add('1 second');
				}
				$scope[$key] = gmdate(DATE_ATOM, $date->getTimestamp());
			}
		}

		return $scope;
	}

	/** @param list<Fact> $facts */
	private function project(RegistryProvider $provider, int $userId, array $facts): array
	{
		$metadata = $provider->getReadMetadata($userId, array_map(static fn(Fact $fact): int => $fact->id, $facts));
		$documentPairs = [];
		foreach ($facts as $fact)
		{
			if (!isset($metadata[$fact->id]))
			{
				throw new \RuntimeException('Registry row is unavailable.');
			}
			$documentPairs[] = ['documentId' => $fact->documentId, 'versionId' => $fact->versionId];
		}
		$documents = [];
		if ($documentPairs !== [])
		{
			$cards = (new CatalogProvider())->getDocumentMetadataByPairs($userId, $documentPairs);
			if (!$cards->isSuccess())
			{
				throw new \RuntimeException('Registry document is unavailable.');
			}
			$documents = $cards->getData()['documents'];
		}
		$rows = [];
		foreach ($facts as $fact)
		{
			if (!isset($documents[$fact->documentId]))
			{
				throw new \RuntimeException('Registry document is unavailable.');
			}
			$document = $documents[$fact->documentId];
			if (!isset($document['versionIds'][$fact->versionId]))
			{
				throw new \RuntimeException('Registry version is unavailable.');
			}
			$subject = $fact->originalSubject;
			$subjectUrl = $metadata[$fact->id]['subjectReadable']
				? Container::getInstance()->getRouter()->getItemDetailUrl($subject->entityTypeId, $subject->entityId)
					?->getUri()
				: null;
			$documentUrl = $this->documentUrl($fact->documentId, $fact->versionId);
			$sourceState = $metadata[$fact->id]['sourceState'];
			$sourceReplace = [
				'#FORM_ID#' => $fact->formId,
				'#SUBMISSION_ID#' => $fact->submissionId,
				'#SOURCE_NAME#' => $fact->sourceName,
			];
			if ($sourceState === 'deleted')
			{
				$source = Loc::getMessage('CRM_LEGAL_REGISTRY_SOURCE_DELETED', $sourceReplace);
			}
			elseif ($sourceState === 'inactive')
			{
				$source = Loc::getMessage('CRM_LEGAL_REGISTRY_SOURCE_ARCHIVED', $sourceReplace);
			}
			else
			{
				$source = Loc::getMessage('CRM_LEGAL_REGISTRY_SOURCE_ACTIVE', $sourceReplace);
			}
			$rows[] = ['id' => $fact->id, 'columns' => [
				'ID' => self::link((string)$fact->id, $this->factUrl($fact->id)),
				'SUBJECT' => self::link(Loc::getMessage('CRM_LEGAL_REGISTRY_SUBJECT_' . $subject->entityTypeId,
					['#ID#' => $subject->entityId]), $subjectUrl),
				'DOCUMENT' => self::link($document['name'], $documentUrl),
				'VERSION' => self::link((string)$fact->versionNumber, $documentUrl),
				'CONTEXT' => htmlspecialcharsbx(Loc::getMessage('CRM_LEGAL_REGISTRY_CRM_FORM')),
				'RECEIVED' => self::date($fact->acceptedAt),
				'EXPIRES' => self::date($fact->expiresAt),
				'STATUS' => htmlspecialcharsbx(Loc::getMessage('CRM_LEGAL_REGISTRY_' . strtoupper($fact->status))),
				'SOURCE' => self::link($source, $sourceState === 'deleted' ? null : $metadata[$fact->id]['sourceUrl']),
			]];
		}

		return $rows;
	}

	private function factUrl(int $factId): ?string
	{
		$path = Manager::getUrl();
		if (!is_string($path) || !self::safeUrl($path))
		{
			return null;
		}

		return (new Uri($path))->addParams(['legal_document' => 'fact', 'factId' => $factId])->getUri();
	}

	private function documentUrl(int $documentId, int $versionId): ?string
	{
		$path = Manager::getUrl();
		if (!is_string($path) || !self::safeUrl($path))
		{
			return null;
		}

		return (new Uri($path))->addParams(['legal_document' => 'card', 'documentId' => $documentId,
			'versionId' => $versionId])->getUri();
	}

	private function nextUrl(?int $cursor): ?string
	{
		return $cursor === null ? null : (new Uri($this->request->getRequestedPage()))->addParams([
			'legal_document' => 'registry', 'cursor' => $cursor,
		])->getUri();
	}

	private static function safeUrl(?string $url): bool
	{
		return $url !== null && str_starts_with($url, '/') && !str_starts_with($url, '//')
			&& preg_match('/[\\\\\x00-\x20]/', $url) !== 1;
	}

	private static function link(string $text, ?string $url): string
	{
		$text = htmlspecialcharsbx($text);

		return self::safeUrl($url) ? '<a href="' . htmlspecialcharsbx($url) . '">' . $text . '</a>' : $text;
	}

	private static function date(?\DateTimeImmutable $value): string
	{
		return $value === null ? '—'
			: htmlspecialcharsbx(DateTime::createFromPhp(\DateTime::createFromImmutable($value))->toUserTime()->toString());
	}

	protected function currentUserId(): int
	{
		$user = $GLOBALS['USER'] ?? null;

		return $user instanceof CUser ? (int)$user->GetID() : 0;
	}

	private static function positiveId(mixed $value): int
	{
		if (!is_int($value) && !is_string($value))
		{
			throw new \InvalidArgumentException('Invalid registry identifier.');
		}
		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		if ($id === false)
		{
			throw new \InvalidArgumentException('Invalid registry identifier.');
		}

		return $id;
	}
}
