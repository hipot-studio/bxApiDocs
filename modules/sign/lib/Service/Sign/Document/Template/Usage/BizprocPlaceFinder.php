<?php

namespace Bitrix\Sign\Service\Sign\Document\Template\Usage;

use Bitrix\Bizproc\Public\Service\Template\ActivityUsageAnalyzer;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Crm;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Loader;
use Bitrix\Sign\Contract\Document\TemplateUsagePlaceFinderInterface;
use Bitrix\Sign\Item\Document\Template\UsagePlace;
use Bitrix\Sign\Item\Document\Template\UsagePlaceCollection;
use Bitrix\Sign\Result\Service\Sign\Document\Template\UsagePlaceSearchResult;

/**
 * Where a template is occupied on the robot canvases of smart processes. The body of a stored template is
 * compressed, so no filter of the database narrows the reading by the uid inside it: every row of the range
 * is read and unpacked. That is why the reading carries a budget - it is what keeps a portal of any size out
 * of a request held open until it is killed - and a reading stopped by the budget is reported as incomplete
 * instead of being passed off as the whole answer.
 *
 * Deletion is never blocked by this search, so a portal without bizproc or crm is answered "not checked" and
 * not "occupied nowhere".
 */
final class BizprocPlaceFinder implements TemplateUsagePlaceFinderInterface
{
	private const PAGE_SIZE = 50;

	/** Milliseconds of reading the answer is built within: every row read is unpacked, so the bound is a time one. */
	private const SCAN_TIME_LIMIT_MS = 1500;

	/** Unpacked rows the answer is built from - the bound of a portal whose rows come faster than the budget. */
	private const SCAN_PASS_LIMIT = 100;

	private const ACTIVITY_TYPE = 'SignB2EDocumentActivity';
	private const ACTIVITY_PROPERTY_TEMPLATE_ID = 'templateId';

	/** @var null|\Closure(int, int): ?array<int, array> */
	private ?\Closure $templateRowsReader;

	/** @var null|\Closure(string, string): ?UsagePlace */
	private ?\Closure $placeDescriber;

	/** @var null|\Closure(): float */
	private ?\Closure $millisecondClock;

	public function __construct(
		?\Closure $templateRowsReader = null,
		?\Closure $placeDescriber = null,
		?\Closure $millisecondClock = null,
	)
	{
		$this->templateRowsReader = $templateRowsReader;
		$this->placeDescriber = $placeDescriber;
		$this->millisecondClock = $millisecondClock;
	}

	public function findByTemplateUid(string $templateUid, int $limit): UsagePlaceSearchResult
	{
		$templateUid = trim($templateUid);
		if ($templateUid === '' || $limit < 1)
		{
			return UsagePlaceSearchResult::createUnchecked();
		}

		$deadline = $this->currentMilliseconds() + self::SCAN_TIME_LIMIT_MS;
		$places = [];
		$scannedRows = 0;
		$lastId = 0;
		$complete = true;

		while (true)
		{
			$rows = $this->readTemplateRows($lastId);
			if ($rows === null)
			{
				return UsagePlaceSearchResult::createUnchecked();
			}

			if ($scannedRows >= self::SCAN_PASS_LIMIT || $this->currentMilliseconds() >= $deadline)
			{
				return $this->buildResult($places, $limit, complete: false);
			}

			// one round-trip for the page's compressed bodies; unpack stays per-row after the budget check
			$rawBodies = $this->readRawTemplateBodies($rows, self::SCAN_PASS_LIMIT - $scannedRows);

			foreach ($rows as $row)
			{
				$lastId = (int)($row['ID'] ?? 0);

				if ($scannedRows >= self::SCAN_PASS_LIMIT || $this->currentMilliseconds() >= $deadline)
				{
					return $this->buildResult($places, $limit, complete: false);
				}

				$template = array_key_exists('TEMPLATE', $row)
					? $row['TEMPLATE']
					: $this->unpackTemplateBody($rawBodies[$lastId] ?? null)
				;
				$scannedRows++;

				if (!$this->usesTemplate($template, $templateUid))
				{
					continue;
				}

				$documentType = (string)($row['DOCUMENT_TYPE'] ?? '');
				$documentStatus = (string)($row['DOCUMENT_STATUS'] ?? '');

				// several robots of one canvas are one place for the user, so the stage is the unit
				$stageKey = $documentType . '@' . $documentStatus;
				if (isset($places[$stageKey]))
				{
					continue;
				}

				$place = $this->describePlace($documentType, $documentStatus, $deadline);
				if ($place === false)
				{
					// ACL denial must not flip placesComplete: that would disclose a private process
					continue;
				}
				if ($place === null)
				{
					$complete = false;

					continue;
				}

				$places[$stageKey] = $place;
				if (count($places) > $limit)
				{
					return $this->buildResult($places, $limit, complete: false);
				}
			}

			if (count($rows) < self::PAGE_SIZE)
			{
				return $this->buildResult($places, $limit, $complete);
			}
		}
	}

	/**
	 * @param array<string, UsagePlace> $places
	 */
	private function buildResult(array $places, int $limit, bool $complete): UsagePlaceSearchResult
	{
		return UsagePlaceSearchResult::createChecked(
			UsagePlaceCollection::fromArray(array_slice(array_values($places), 0, $limit)),
			complete: $complete,
		);
	}

	/**
	 * A page of automation-template headers (no TEMPLATE body): keyset paging stays cheap, and the expensive
	 * unpack is done one id at a time after the budget check. Null means the modules are missing.
	 *
	 * @return array<int, array>|null
	 */
	private function readTemplateRows(int $afterId): ?array
	{
		if ($this->templateRowsReader !== null)
		{
			return ($this->templateRowsReader)($afterId, self::PAGE_SIZE);
		}

		if (!Loader::includeModule('bizproc') || !Loader::includeModule('crm'))
		{
			return null;
		}

		return WorkflowTemplateTable::query()
			->setSelect(['ID', 'DOCUMENT_TYPE', 'DOCUMENT_STATUS'])
			->where('MODULE_ID', 'crm')
			->where('ENTITY', Crm\Integration\BizProc\Document\Dynamic::class)
			->where('AUTO_EXECUTE', \CBPDocumentEventType::Automation)
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::PAGE_SIZE)
			->fetchAll()
		;
	}

	/**
	 * Compressed TEMPLATE blobs for a page of headers, keyed by id. Raw SQL keeps the ArrayField
	 * unserialize callback off the wire so the scan budget can still stop before each unpack.
	 * Rows that already carry TEMPLATE (tests / injected readers) are skipped.
	 *
	 * @param array<int, array> $rows
	 * @return array<int, mixed>
	 */
	private function readRawTemplateBodies(array $rows, int $maxBodies): array
	{
		if ($maxBodies < 1)
		{
			return [];
		}

		$ids = [];
		foreach ($rows as $row)
		{
			if (array_key_exists('TEMPLATE', $row))
			{
				continue;
			}

			$id = (int)($row['ID'] ?? 0);
			if ($id > 0)
			{
				$ids[] = $id;
				if (count($ids) >= $maxBodies)
				{
					break;
				}
			}
		}

		if ($ids === [])
		{
			return [];
		}

		$connection = Application::getConnection();
		$sql = (new SqlExpression(
			'SELECT ID, TEMPLATE FROM ?# WHERE ID IN (?@)',
			WorkflowTemplateTable::getTableName(),
			$ids,
		))->compile();

		$bodies = [];
		$result = $connection->query($sql);
		while ($row = $result->fetch())
		{
			$bodies[(int)$row['ID']] = $row['TEMPLATE'] ?? null;
		}

		return $bodies;
	}

	private function unpackTemplateBody(mixed $rawBody): mixed
	{
		if ($rawBody === null || $rawBody === '')
		{
			return null;
		}

		return WorkflowTemplateTable::getFromSerializedForm($rawBody);
	}

	private function usesTemplate(mixed $template, string $templateUid): bool
	{
		if (!is_array($template))
		{
			return false;
		}

		foreach (ActivityUsageAnalyzer::collectTemplateActivities($template) as $activity)
		{
			if (strcasecmp((string)($activity['Type'] ?? ''), self::ACTIVITY_TYPE) !== 0)
			{
				continue;
			}

			// the property is declared an int and holds the uid of the template
			$storedUid = $activity['Properties'][self::ACTIVITY_PROPERTY_TEMPLATE_ID] ?? null;
			if (is_scalar($storedUid) && (string)$storedUid === $templateUid)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return UsagePlace|false|null UsagePlace when named; false when ACL hides the process (keep complete);
	 *         null when the place cannot be named for a technical reason (mark incomplete).
	 */
	private function describePlace(string $documentType, string $documentStatus, float $deadline): UsagePlace|false|null
	{
		if ($this->placeDescriber !== null)
		{
			return ($this->placeDescriber)($documentType, $documentStatus);
		}

		if ($documentType === '' || $documentStatus === '' || !Loader::includeModule('crm'))
		{
			return null;
		}

		if ($this->currentMilliseconds() >= $deadline)
		{
			return null;
		}

		$entityTypeId = \CCrmOwnerType::ResolveID($documentType);
		$factory = $entityTypeId > 0
			? Crm\Service\Container::getInstance()->getFactory($entityTypeId)
			: null
		;
		if ($factory === null)
		{
			return null;
		}

		$categoryId = 0;
		if ($factory->isCategoriesSupported())
		{
			$resolvedCategoryId = $this->resolveCategoryIdFromStatus($documentStatus);
			if ($resolvedCategoryId === null)
			{
				return null;
			}

			$categoryId = $resolvedCategoryId;
		}

		$permissions = Crm\Service\Container::getInstance()->getUserPermissions();
		if (!$permissions->entityType()->canReadItemsInCategory($entityTypeId, $categoryId))
		{
			return false;
		}

		$stageTitle = $this->loadStageTitle($factory, $documentStatus, $categoryId, $deadline);
		if ($stageTitle === null)
		{
			return null;
		}

		$automationUrl = $permissions->automation()->canEdit($entityTypeId, $categoryId)
			? Crm\Service\Container::getInstance()->getRouter()->getAutomationUrl($entityTypeId, $categoryId)
			: null
		;

		return new UsagePlace(
			processTitle: $factory->getEntityDescription(),
			stageTitle: $stageTitle,
			url: $automationUrl?->getUri(),
		);
	}

	/**
	 * Stage title after ACL: category is already known from DOCUMENT_STATUS, so stages of a denied
	 * funnel are never loaded into the broker.
	 */
	private function loadStageTitle(
		Crm\Service\Factory $factory,
		string $documentStatus,
		int $categoryId,
		float $deadline,
	): ?string
	{
		if ($this->currentMilliseconds() >= $deadline)
		{
			return null;
		}

		$stage = $factory->isCategoriesSupported()
			? $factory->getStageFromCategory($categoryId, $documentStatus)
			: $factory->getStageFromCategory(null, $documentStatus)
		;

		return $stage === null ? null : (string)$stage->getName();
	}

	/**
	 * Dynamic CRM statuses look like DT{type}_{category}:{code}; the category is what loads only that
	 * funnel's stages. An unexpected form is left unanswered rather than scanned across all funnels.
	 */
	private function resolveCategoryIdFromStatus(string $documentStatus): ?int
	{
		if (preg_match('/^DT\d+_(\d+):/', $documentStatus, $matches) !== 1)
		{
			return null;
		}

		return (int)$matches[1];
	}

	private function currentMilliseconds(): float
	{
		return $this->millisecondClock !== null ? ($this->millisecondClock)() : microtime(true) * 1000;
	}
}
