<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template\Entity;

use Bitrix\Bizproc\Internal\Entity\Trigger\TriggerSelectionKey;
use Bitrix\Bizproc\Internal\Entity\Trigger\TriggerSelectionKeyCollection;
use Bitrix\Bizproc\Internal\Repository\Trigger\TriggerSelectionKeyRepository;
use Bitrix\Bizproc\Internal\Service\ProcessControl\SubscriptionRegistry;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSubscriptionSync;
use Bitrix\Bizproc\Internal\Service\StartPoint\StartPointRegistryReader;
use Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduledTriggerSyncService;
use Bitrix\Bizproc\Public\Activity\Configurator;
use Bitrix\Bizproc\Public\Activity\Interface\TriggerSelectionKeyProvider;
use Bitrix\Bizproc\Public\Entity\Trigger\Section;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Bizproc\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Localization\Loc;
use Bitrix\Bizproc\Internal\Service\Trigger\ApplyRulesRepairService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Web\Json;

/**
 * Class WorkflowTemplateTriggerTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowTemplateTrigger_Query query()
 * @method static EO_WorkflowTemplateTrigger_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowTemplateTrigger_Result getById($id)
 * @method static EO_WorkflowTemplateTrigger_Result getList(array $parameters = [])
 * @method static EO_WorkflowTemplateTrigger_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplateTrigger createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplateTrigger_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplateTrigger wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplateTrigger_Collection wakeUpCollection($rows)
 */
class WorkflowTemplateTriggerTable extends DataManager
{
	use UpdateByFilterTrait;

	/** Published after the trigger registry of a template has been synchronized. */
	public const ON_TRIGGERS_CHANGED_EVENT = 'OnWorkflowTemplateTriggersChanged';

	private const EMPTY_APPLY_RULES_JSON = '[]';

	private const MAX_APPLY_RULES_BYTES = 65535;

	private const STORED_APPLY_RULES_ALIAS = 'STORED_APPLY_RULES';

	public static function getTableName(): string
	{
		return 'b_bp_workflow_template_trigger';
	}

	public static function getMap(): array
	{
		return [
			(new ORM\Fields\IntegerField('TEMPLATE_ID'))
				->configurePrimary()
				->configureRequired(),
			(new ORM\Fields\StringField('TRIGGER_NAME'))
				->configurePrimary()
				->configureRequired()
				->addValidator(new LengthValidator(1, 128)),
			(new ORM\Fields\StringField('TRIGGER_TYPE'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 128)),
			(new ORM\Fields\ArrayField('APPLY_RULES'))
				->addValidator(static function (mixed $value, mixed $primary, array $row): bool|string {
					return self::validateApplyRulesLength(
						$value,
						(string)($row['TRIGGER_NAME'] ?? $primary['TRIGGER_NAME'] ?? ''),
					);
				}),
			(new ORM\Fields\StringField('MODULE_ID'))
				->addValidator(new LengthValidator(1, 32)),
			(new ORM\Fields\StringField('ENTITY'))
				->addValidator(new LengthValidator(1, 64)),
			(new ORM\Fields\StringField('DOCUMENT_TYPE'))
				->addValidator(new LengthValidator(1, 128)),
			(new ORM\Fields\IntegerField('AUTHOR_ID'))
				->configureDefaultValue(0),
			new ORM\Fields\Relations\Reference(
				'TEMPLATE',
				WorkflowTemplateTable::class,
				ORM\Query\Join::on('this.TEMPLATE_ID', 'ref.ID'),
				['join_type' => 'INNER'],
			),
		];
	}

	/**
	 * Every write of the registry ends here: the ORM calls it after add, update and delete, the writes by SQL of
	 * this table call it themselves. The start points of the catalogue are read off the registry.
	 */
	public static function cleanCache(): void
	{
		parent::cleanCache();
		StartPointRegistryReader::invalidateCatalog();
	}

	/**
	 * @param int|null $authorId the user who wrote the graph, null - written by no user
	 */
	public static function onTemplateAdd(int $id, array $template, bool $active = true, ?int $authorId = null): void
	{
		self::syncByTemplate($id, $template, $active, $authorId);
	}

	/**
	 * @param int|null $authorId the user who wrote the graph by this update; null - the graph was not written
	 *     (activation) or was written by no user, the author of the rows already stored stays
	 */
	public static function onTemplateUpdate(int $id, ?int $authorId = null): void
	{
		$templateRow = WorkflowTemplateTable::query()
			->where('ID', $id)
			->setSelect(['TEMPLATE', 'ACTIVE'])
			->setLimit(1)
			->fetch()
		;
		$template = $templateRow['TEMPLATE'] ?? [];
		$active = ($templateRow['ACTIVE'] ?? 'Y') === 'Y';
		self::syncByTemplate($id, $template, $active, $authorId);
	}

	public static function onTemplateDelete(int $id): void
	{
		$storedTriggers = self::selectStoredTriggers($id);
		$removedTriggers = self::deleteUnused($id, $storedTriggers);
		self::getSelectionKeyRepository()->deleteForTemplate($id);
		self::invalidateProcessControlSubscriptions(array_column($storedTriggers, 'TRIGGER_TYPE'));
		self::syncRunScan(static fn(RunScanSubscriptionSync $sync) => $sync->removeTemplate($id));

		WorkflowTemplateSectionTable::deleteByTemplate($id);

		ServiceLocator::getInstance()->get(ScheduledTriggerSyncService::class)
					  ->syncByTemplate($id)
		;

		self::publishTriggersChanged($id, false, [], $removedTriggers);
	}

	/**
	 * Tells a row whose rules were never built. Empty rules are stored as '[]' (the json encoding of an empty
	 * array), the null and '' checks cover historic rows. The resync selects the rows to repair by the same
	 * condition, so both the selection and the write share one definition of "no rules stored".
	 *
	 * The values are passed as SQL expressions: the ArrayField of the map would otherwise serialize them.
	 */
	public static function getEmptyApplyRulesFilter(): ConditionTree
	{
		return Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->whereNull('APPLY_RULES')
			->where('APPLY_RULES', new SqlExpression('?s', ''))
			->where('APPLY_RULES', new SqlExpression('?s', self::EMPTY_APPLY_RULES_JSON))
		;
	}

	/**
	 * Tells a row whose rules were never built, as a raw SQL condition.
	 *
	 * @deprecated use {@see self::getEmptyApplyRulesFilter()}
	 *
	 * @return array{0: string, 1: list<string>} sql condition and its parameters
	 */
	public static function getEmptyApplyRulesCondition(): array
	{
		return [
			'(APPLY_RULES IS NULL OR APPLY_RULES = ?s OR APPLY_RULES = ?s)',
			['', self::EMPTY_APPLY_RULES_JSON],
		];
	}

	public static function resyncApplyRules(int $templateId): void
	{
		$rows = self::query()
			->registerRuntimeField(new ORM\Fields\ExpressionField('STORED_APPLY_RULES', '%s', 'APPLY_RULES'))
			->setSelect(['TRIGGER_NAME', 'TRIGGER_TYPE', 'STORED_APPLY_RULES', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
			->where('TEMPLATE_ID', $templateId)->fetchAll();
		(new ApplyRulesRepairService())->repairBatch($templateId, $rows);
	}

	private static function fillRowFromActivity(\CBPActivity|\IBPTriggerActivity $activity): array
	{
		return [
			'TRIGGER_NAME' => $activity->getName(),
			'TRIGGER_TYPE' => $activity->getType(),
			'APPLY_RULES' => $activity->createApplyRules(),
			'CONFIGURATION' => $activity->getConfigurator(),
			'SELECTION_KEY' => $activity instanceof TriggerSelectionKeyProvider
				? $activity->getSelectionKey()
				: null
			,
		];
	}

	public static function validateTemplateApplyRules(array $template): void
	{
		if (($template[0]['Type'] ?? null) !== NodesToTemplate::ROOT_NODE_TYPE)
		{
			return;
		}

		self::prepareTriggerRows(self::filterTriggersByActivities($template[0]['Children'] ?? []));
	}

	private static function prepareTriggerRows(array $triggers): array
	{
		$rows = [];
		foreach ($triggers as $trigger)
		{
			$columns = self::buildRowColumns($trigger);
			if ($columns !== null)
			{
				$rows[] = ['TRIGGER_NAME' => $trigger['TRIGGER_NAME'], ...$columns];
			}
		}

		return $rows;
	}

	private static function syncByTemplate(
		int $templateId,
		array $template,
		bool $active = true,
		?int $authorId = null,
	): void
	{
		if ($template[0]['Type'] !== NodesToTemplate::ROOT_NODE_TYPE)
		{
			return;
		}

		$triggers = self::filterTriggersByActivities($template[0]['Children']);
		$storedTriggers = self::selectStoredTriggers($templateId);

		$changedTriggers = [];
		$writtenTriggers = [];
		if ($active)
		{
			$preparedRows = self::prepareTriggerRows($triggers);
			$removedTriggers = self::deleteUnused($templateId, $storedTriggers, $triggers);
			$writtenTriggers = static::upsert($templateId, $preparedRows, $authorId);
			self::getSelectionKeyRepository()->syncForTemplate(
				$templateId,
				self::buildSelectionKeys($templateId, $triggers),
			);

			[$changedTriggers, $retypedTriggers] = self::diffWrittenTriggers($writtenTriggers, $storedTriggers);
			$removedTriggers = [...$removedTriggers, ...$retypedTriggers];
		}
		else
		{
			$removedTriggers = self::deleteUnused($templateId, $storedTriggers);
			self::getSelectionKeyRepository()->deleteForTemplate($templateId);
		}
		// the scanner subscribes the nodes the registry holds, in the same write
		$writtenNames = array_column($writtenTriggers, 'TRIGGER_NAME');
		self::syncRunScan(static fn(RunScanSubscriptionSync $sync) => $sync->sync(
			$templateId,
			$active,
			array_values(array_filter(
				$triggers,
				static fn(array $trigger): bool => in_array((string)$trigger['TRIGGER_NAME'], $writtenNames, true),
			)),
			array_column($changedTriggers, 'name'),
		));
		self::updateSectionsByTriggers($templateId, $triggers);
		self::invalidateProcessControlSubscriptions([
			...array_column($storedTriggers, 'TRIGGER_TYPE'),
			...array_column($triggers, 'TRIGGER_TYPE'),
		]);

		ServiceLocator::getInstance()->get(ScheduledTriggerSyncService::class)
			->syncByTemplate($templateId, $triggers, $active)
		;

		self::publishTriggersChanged($templateId, $active, $changedTriggers, $removedTriggers);
	}

	/**
	 * The subscriptions of the run scanner follow the trigger rows, but the save of a template never fails for the
	 * scanner: a failure is logged, and the subscriptions are brought in line by the next save or the cleanup.
	 *
	 * @param \Closure(RunScanSubscriptionSync): void $call
	 */
	private static function syncRunScan(\Closure $call): void
	{
		try
		{
			$call(new RunScanSubscriptionSync());
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	/**
	 * The subscribers of the process control nodes are cached: a write before or after which the template holds
	 * such a node drops the cache.
	 *
	 * @param list<string> $triggerTypes
	 */
	private static function invalidateProcessControlSubscriptions(array $triggerTypes): void
	{
		if ($triggerTypes === [])
		{
			return;
		}

		ServiceLocator::getInstance()->get(SubscriptionRegistry::class)->invalidateForTriggerTypes($triggerTypes);
	}

	/**
	 * @param array $activities
	 *
	 * @return array{
	 *     TRIGGER_NAME: string,
	 *     TRIGGER_TYPE: string,
	 *     APPLY_RULES: array,
	 *     CONFIGURATION: Configurator,
	 *     SELECTION_KEY: ?string
	 * }
	 * @throws \CBPArgumentOutOfRangeException
	 */
	public static function filterTriggersByActivities(array $activities): array
	{
		$result = [];
		$triggers = array_filter(
			$activities,
			static fn($activity) => \CBPRuntime::getRuntime()->isTriggerActivity((string)$activity['Type'])
		);

		if (!$triggers)
		{
			return $result;
		}

		foreach ($triggers as $trigger)
		{
			$isActivated = $trigger['Activated'] ?? 'Y';
			if ($isActivated !== 'Y')
			{
				continue;
			}

			\CBPRuntime::getRuntime()->includeActivityFile($trigger['Type']);
			$triggerInstance = \CBPActivity::createInstance($trigger['Type'], $trigger['Name']);
			if (!($triggerInstance instanceof \IBPTriggerActivity))
			{
				continue; // todo: trigger error?
			}
			$triggerInstance->initializeFromArray($trigger['Properties']);

			$result[] = self::fillRowFromActivity($triggerInstance);
		}

		return $result;
	}

	/**
	 * The rows the registry holds for the template right now, keyed by the node name.
	 *
	 * The rules are taken as the stored text and never decoded: every write of the column stores the encoding
	 * buildRowColumns() builds, so a stored row and a freshly built one compare byte for byte. Decoding them
	 * would leave the write path of every template of the portal at the mercy of a single row - a value the
	 * database truncated on the way in throws out of fetch(), and neither the save nor the deletion of the
	 * template gets past this selection. Text nobody can read matches no freshly built rules, so such a row
	 * is published as changed and the write that follows makes it readable again. An absent value reads as
	 * the empty rules it means, the way the ArrayField of the map reads it.
	 *
	 * @return array<string, array{TRIGGER_TYPE: string, APPLY_RULES: string}>
	 */
	private static function selectStoredTriggers(int $templateId): array
	{
		$iterator = static::query()
			->registerRuntimeField(
				new ORM\Fields\ExpressionField(self::STORED_APPLY_RULES_ALIAS, '%s', 'APPLY_RULES'),
			)
			->setSelect(['TRIGGER_NAME', 'TRIGGER_TYPE', self::STORED_APPLY_RULES_ALIAS])
			->where('TEMPLATE_ID', $templateId)
			->exec()
		;

		$storedTriggers = [];
		while ($row = $iterator->fetch())
		{
			$storedRules = (string)($row[self::STORED_APPLY_RULES_ALIAS] ?? '');

			$storedTriggers[(string)$row['TRIGGER_NAME']] = [
				'TRIGGER_TYPE' => (string)$row['TRIGGER_TYPE'],
				'APPLY_RULES' => $storedRules === '' ? self::EMPTY_APPLY_RULES_JSON : $storedRules,
			];
		}

		return $storedTriggers;
	}

	/**
	 * @param array<string, array{TRIGGER_TYPE: string, APPLY_RULES: string}> $storedTriggers
	 *
	 * @return list<array{name: string, type: string}> the nodes the registry no longer holds
	 */
	private static function deleteUnused(int $templateId, array $storedTriggers, array $triggers = []): array
	{
		$keptNames = array_column($triggers, 'TRIGGER_NAME');

		$removedTriggers = [];
		foreach ($storedTriggers as $storedName => $storedTrigger)
		{
			$name = (string)$storedName;
			if (in_array($name, $keptNames, true))
			{
				continue;
			}

			static::delete(['TEMPLATE_ID' => $templateId, 'TRIGGER_NAME' => $name]);
			$removedTriggers[] = ['name' => $name, 'type' => $storedTrigger['TRIGGER_TYPE']];
		}

		return $removedTriggers;
	}

	/**
	 * The author is written only by a user: a write by no user stores 0 in a new row and keeps the author of
	 * a stored one - it is who wrote the graph that a process control handler runs on behalf of. A write by a
	 * user moves the author of every row of the template, the ones skipped here included, so that the template
	 * has a single author.
	 *
	 * @return list<array{TRIGGER_NAME: string, TRIGGER_TYPE: string, APPLY_RULES: string}> the rows written
	 */
	private static function upsert(int $templateId, array $triggers, ?int $authorId = null): array
	{
		$authorId = ($authorId ?? 0) > 0 ? $authorId : null;

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = static::getTableName();
		$primary = ['TEMPLATE_ID', 'TRIGGER_NAME'];

		$writtenTriggers = [];
		foreach ($triggers as $columns)
		{
			$name = $columns['TRIGGER_NAME'];
			unset($columns['TRIGGER_NAME']);
			$insert = [
				'TEMPLATE_ID' => $templateId,
				'TRIGGER_NAME' => $name,
				...$columns,
				'AUTHOR_ID' => $authorId ?? 0,
			];
			$update = $authorId === null ? $columns : [...$columns, 'AUTHOR_ID' => $authorId];

			$queries = $sqlHelper->prepareMerge($tableName, $primary, $insert, $update);

			foreach ($queries as $query)
			{
				$connection->queryExecute($query);
			}

			$writtenTriggers[] = [
				'TRIGGER_NAME' => (string)$name,
				'TRIGGER_TYPE' => $columns['TRIGGER_TYPE'],
				'APPLY_RULES' => $columns['APPLY_RULES'],
			];
		}

		$isWritten = $writtenTriggers !== [];
		if ($authorId !== null)
		{
			$isWritten = static::updateByFilter(
				['=TEMPLATE_ID' => $templateId, '!=AUTHOR_ID' => $authorId],
				['AUTHOR_ID' => $authorId],
			) > 0 || $isWritten;
		}

		if ($isWritten)
		{
			static::cleanCache();
		}

		return $writtenTriggers;
	}

	/**
	 * The nodes the write has really changed. Every trigger row of the template body is rewritten on each
	 * save, so the written rows are compared against the ones the registry held before the write.
	 *
	 * A node that kept its name and changed its type is reported as the old node gone and a new one created:
	 * a consumer tells its own nodes by their type.
	 *
	 * @param list<array{TRIGGER_NAME: string, TRIGGER_TYPE: string, APPLY_RULES: string}> $writtenTriggers
	 * @param array<string, array{TRIGGER_TYPE: string, APPLY_RULES: string}> $storedTriggers
	 *
	 * @return array{0: list<array{name: string, type: string}>, 1: list<array{name: string, type: string}>}
	 *         the changed nodes and the retyped ones under the type they leave behind
	 */
	private static function diffWrittenTriggers(array $writtenTriggers, array $storedTriggers): array
	{
		$changedTriggers = [];
		$retypedTriggers = [];

		foreach ($writtenTriggers as $written)
		{
			$name = $written['TRIGGER_NAME'];
			$stored = $storedTriggers[$name] ?? null;

			if ($stored !== null)
			{
				if ($stored['TRIGGER_TYPE'] !== $written['TRIGGER_TYPE'])
				{
					$retypedTriggers[] = ['name' => $name, 'type' => $stored['TRIGGER_TYPE']];
				}
				elseif ($stored['APPLY_RULES'] === $written['APPLY_RULES'])
				{
					continue;
				}
			}

			$changedTriggers[] = ['name' => $name, 'type' => $written['TRIGGER_TYPE']];
		}

		return [$changedTriggers, $retypedTriggers];
	}

	/**
	 * Tells the modules that index the triggers of a template what the sync has just changed.
	 *
	 * The payload carries the name and the type of a node, not its row: a name is unique inside its template
	 * only, so a consumer keys its own data by the pair of the template and the name, while the type tells it
	 * whether the node is one of its own at all. A deactivated or a deleted template keeps no rows, and every
	 * node that is gone arrives in removed - a consumer that never hears about them goes on acting by rules
	 * the portal no longer holds.
	 *
	 * A sync that changed and removed nothing publishes nothing: there is no node for a consumer to act on.
	 *
	 * @param list<array{name: string, type: string}> $changedTriggers
	 * @param list<array{name: string, type: string}> $removedTriggers
	 */
	private static function publishTriggersChanged(
		int $templateId,
		bool $isActive,
		array $changedTriggers,
		array $removedTriggers,
	): void
	{
		$changedTriggers = self::deduplicateTriggers($changedTriggers);
		$removedTriggers = self::deduplicateTriggers($removedTriggers);

		if (!$changedTriggers && !$removedTriggers)
		{
			return;
		}

		// Sent at the end of the hit: the write runs inside a transaction of whoever saves the template, and a
		// consumer woken inside it reads the registry on a connection of its own, where nothing is committed yet
		Application::getInstance()->addBackgroundJob(
			static function () use ($templateId, $isActive, $changedTriggers, $removedTriggers): void {
				(new Event('bizproc', self::ON_TRIGGERS_CHANGED_EVENT, [
					'templateId' => $templateId,
					'isActive' => $isActive,
					'changed' => $changedTriggers,
					'removed' => $removedTriggers,
				]))->send();
			},
		);
	}

	/**
	 * Keyed by the pair the payload carries: array_unique compares the records loosely, and two numeric
	 * names compare as numbers, which would take one of the nodes out of the payload.
	 *
	 * @param list<array{name: string, type: string}> $triggers
	 *
	 * @return list<array{name: string, type: string}>
	 */
	private static function deduplicateTriggers(array $triggers): array
	{
		$unique = [];

		foreach ($triggers as $trigger)
		{
			$unique[$trigger['name'] . "\0" . $trigger['type']] = $trigger;
		}

		return array_values($unique);
	}

	private static function buildSelectionKeys(int $templateId, array $triggers): TriggerSelectionKeyCollection
	{
		$keys = new TriggerSelectionKeyCollection();
		foreach ($triggers as $trigger)
		{
			if (($trigger['SELECTION_KEY'] ?? '') !== '')
			{
				$keys->add(
					new TriggerSelectionKey(
						$templateId,
						$trigger['TRIGGER_NAME'],
						$trigger['TRIGGER_TYPE'],
						$trigger['SELECTION_KEY'],
					)
				);
			}
		}

		return $keys;
	}

	private static function getSelectionKeyRepository(): TriggerSelectionKeyRepository
	{
		return ServiceLocator::getInstance()->get(TriggerSelectionKeyRepository::class);
	}

	/**
	 * A row is not stored at all when the configurator gives no complete document type.
	 *
	 * @return array{
	 *     TRIGGER_TYPE: string,
	 *     APPLY_RULES: string,
	 *     MODULE_ID: string,
	 *     ENTITY: string,
	 *     DOCUMENT_TYPE: string
	 * }|null
	 */
	private static function buildRowColumns(array $trigger): ?array
	{
		/** @var $configuration Configurator */
		$configuration = $trigger['CONFIGURATION'];
		$documentComplexType = $configuration->getDocumentComplexType()?->toArray();
		[$moduleId, $entity, $documentType] = $documentComplexType ?? [null, null, null];

		if (!$moduleId || !$entity || !$documentType)
		{
			return null;
		}

		$json = self::encodeApplyRules($trigger['TRIGGER_NAME'], $trigger['APPLY_RULES']);

		return [
			'TRIGGER_TYPE' => $trigger['TRIGGER_TYPE'],
			'APPLY_RULES' => $json,
			'MODULE_ID' => $moduleId,
			'ENTITY' => $entity,
			'DOCUMENT_TYPE' => $documentType,
		];
	}

	public static function encodeApplyRules(string $triggerName, array $rules): string
	{
		$json = Json::encode($rules, 0);
		$message = self::validateApplyRulesJsonLength($json, $triggerName);
		if ($message !== true)
		{
			throw new \CBPWorkflowTemplateValidationException($message, [[
				'code' => 'APPLY_RULES_TOO_LARGE',
				'message' => $message,
				'activityName' => $triggerName,
			]]);
		}

		return $json;
	}

	public static function validateApplyRulesLength(mixed $rules, string $triggerName = ''): bool|string
	{
		return self::validateApplyRulesJsonLength(Json::encode($rules, 0), $triggerName);
	}

	private static function validateApplyRulesJsonLength(string $json, string $triggerName): bool|string
	{
		if (self::getEntity()->getConnection()->getType() === 'pgsql')
		{
			return true;
		}

		$bytes = strlen($json);
		if ($bytes <= self::MAX_APPLY_RULES_BYTES)
		{
			return true;
		}

		return Loc::getMessage('BIZPROC_WORKFLOW_TEMPLATE_APPLY_RULES_TOO_LARGE', [
			'#NAME#' => $triggerName,
			'#SIZE#' => $bytes,
			'#LIMIT#' => self::MAX_APPLY_RULES_BYTES,
		]);
	}

	public static function updateSectionsByTriggers(int $templateId, array $triggers): void
	{
		$sections = [];
		foreach ($triggers as $trigger)
		{
			/** @var $configuration Configurator */
			$configuration = $trigger['CONFIGURATION'];
			foreach ($configuration->getSections() as $section)
			{
				if ($section->id)
				{
					$sections[$section->id][$section->path ?? ''] ??= $section;
				}
			}
		}

		self::provideSectionsToTemplate($sections, $templateId);
	}

	/**
	 * @param array<string, array<Section>> $sections sections grouped by section id
	 * @param int $templateId
	 *
	 * @return void
	 */
	public static function provideSectionsToTemplate(array $sections, int $templateId): void
	{
		// A delete by TEMPLATE_ID of a template without rows (a new one) locks the gap at the end of the index, and two
		// templates saved at once deadlock on their inserts into it. A template with rows keeps the delete: it is
		// a current read, so two saves of one template never take away each other's rows.
		if (self::hasStoredSections($templateId))
		{
			WorkflowTemplateSectionTable::deleteByTemplate($templateId);
		}

		$sectionsToStore = [];
		foreach ($sections as $sectionsByPath)
		{
			foreach ($sectionsByPath as $section)
			{
				$sectionsToStore[] = $section;
			}
		}

		WorkflowTemplateSectionTable::upsertSections($templateId, $sectionsToStore);
	}

	private static function hasStoredSections(int $templateId): bool
	{
		$row = WorkflowTemplateSectionTable::query()
			->setSelect(['ID'])
			->where('TEMPLATE_ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return (bool)$row;
	}
}
