<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\JournalFilter;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\JournalSample;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\JournalSummaryBuilder;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\TemplateActivityCatalog;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\TemplateJournalGuard;
use Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal\TemplateJournalService;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\TemplateJournalProvider;
use Bitrix\Bizproc\Public\Service\Analytics\EditorLink;
use Bitrix\Bizproc\Public\Service\Analytics\EntryPoint;
use Bitrix\Main\Application;
use Bitrix\Main\Grid;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Filter;
use Bitrix\Main\UI\PageNavigation;

/**
 * Internal page of the journal of one workflow template; the template is named only by the address of the page.
 *
 * Declares no server actions on purpose: the reloads of its lists come to the same slider.php and pass the
 * same guard. The journal is sampled only by an explicit apply or an entry from the product with a valid
 * sessid; everything else reads the cache of the sample, and reads the journal again only for a sample too
 * large for the cache.
 */
class BizprocDiagnosticsTemplateJournal extends CBitrixComponent
{
	public const FILTER_ID = 'bizproc_template_journal';
	public const SUMMARY_GRID_ID = 'bizproc_template_journal_summary';
	public const RECORDS_GRID_ID = 'bizproc_template_journal_records';

	public const STATE_NO_SELECTION = 'NO_SELECTION';
	public const STATE_NO_TEMPLATE = 'NO_TEMPLATE';
	public const STATE_NOT_SAMPLED = 'NOT_SAMPLED';
	public const STATE_READY = 'READY';
	public const STATE_EMPTY = 'EMPTY';

	public const FIELD_PERIOD = 'PERIOD';
	public const FIELD_ACTIVITY = 'ACTIVITY';
	public const FIELD_TYPE = 'TYPE';

	public const RECORD_TYPES = [
		\CBPTrackingType::Error,
		\CBPTrackingType::FaultActivity,
		\CBPTrackingType::ExecuteActivity,
		\CBPTrackingType::CloseActivity,
		\CBPTrackingType::CancelActivity,
		\CBPTrackingType::SkipActivity,
		\CBPTrackingType::Custom,
		\CBPTrackingType::Report,
		\CBPTrackingType::AttachedEntity,
		\CBPTrackingType::Trigger,
	];

	private const PRESET_DEFAULT = 'journal_errors';
	private const DEFAULT_PAGE_SIZE = 20;

	private const LIST_URL = '/bizproc/templateprocesses/';
	private const EDITOR_URL = '/bizprocdesigner/editor/?ID=';

	private TemplateJournalService $service;

	public static function respondNotFound(): void
	{
		\CHTTP::SetStatus('404 Not Found');

		global $APPLICATION;
		// After the header of the site the work area is replaced, as for any missing page of a component.
		if (self::getNotFoundPage() !== null && $APPLICATION->RestartWorkarea())
		{
			self::showNotFoundPage();
		}
	}

	/**
	 * The "not found" page of the site; it brings its own header and footer and ends the hit.
	 * A site without such a page is left to the caller.
	 */
	public static function showNotFoundPage(): void
	{
		$page = self::getNotFoundPage();
		if ($page === null)
		{
			return;
		}

		if (!defined('ERROR_404'))
		{
			define('ERROR_404', 'Y');
		}
		if (!defined('BX_URLREWRITE'))
		{
			define('BX_URLREWRITE', true);
		}

		global $APPLICATION, $USER;
		require $page;
		die();
	}

	private static function getNotFoundPage(): ?string
	{
		$page = Application::getDocumentRoot() . '/404.php';

		return is_file($page) ? $page : null;
	}

	public function onPrepareComponentParams($arParams)
	{
		$arParams['JOURNAL_PARTIAL'] = ($arParams['JOURNAL_PARTIAL'] ?? 'N') === 'Y' ? 'Y' : 'N';
		$templateId = $arParams['TEMPLATE_ID'] ?? null;
		$arParams['TEMPLATE_ID'] = is_scalar($templateId) && preg_match('/^[0-9]+$/D', (string)$templateId) === 1 ? (int)$templateId : 0;

		return $arParams;
	}

	public function executeComponent()
	{
		if (!Loader::includeModule('bizproc') || !(new TemplateJournalGuard())->isOpen())
		{
			self::respondNotFound();

			return null;
		}

		$this->service = new TemplateJournalService();
		$this->fillResult();
		$this->includeComponentTemplate();

		return null;
	}

	private function fillResult(): void
	{
		$templateId = $this->arParams['TEMPLATE_ID'];
		$fields = $this->getFilterFields($templateId, []);
		$filterOptions = new Filter\Options(self::FILTER_ID, $this->getPresets());
		if ($this->isEntry())
		{
			$this->enterPreset($filterOptions);
		}
		$values = $filterOptions->getFilter($fields);

		$this->arResult = [
			'state' => self::STATE_NO_SELECTION,
			'templateId' => $templateId,
			'templateName' => '',
			'filter' => [
				'id' => self::FILTER_ID,
				'gridId' => self::RECORDS_GRID_ID,
				'fields' => $fields,
				'presets' => $this->getPresets(),
			],
			'recordTypes' => $this->getRecordTypeTitles(),
			'summary' => [],
			'summaryCount' => 0,
			'summaryNavigation' => $this->createNavigation(self::SUMMARY_GRID_ID),
			'records' => [],
			'recordCount' => 0,
			'navigation' => $this->createNavigation(self::RECORDS_GRID_ID),
			'period' => null,
			'warnings' => [],
			'processCount' => 0,
			'oldestStarted' => null,
			'group' => null,
			'groupInfo' => null,
			'editorUrl' => null,
			'listUrl' => self::LIST_URL,
		];

		if ($templateId <= 0)
		{
			return;
		}

		$template = $this->service->open($templateId);
		if ($template === null)
		{
			$this->arResult['state'] = self::STATE_NO_TEMPLATE;

			return;
		}

		$catalog = $template['catalog'];
		$this->arResult['templateName'] = sprintf('%s [%d]', $template['name'], $templateId);
		if ($template['type'] === WorkflowTemplateType::Nodes->value)
		{
			$this->arResult['editorUrl'] = EditorLink::withEntryPoint(
				self::EDITOR_URL . $templateId,
				EntryPoint::Journal,
			);
		}

		$journalFilter = $this->createJournalFilter($templateId, $values);
		$this->arResult['period'] = [
			'from' => $journalFilter->from->getTimestamp(),
			'to' => $journalFilter->to->getTimestamp(),
		];
		$sample = $this->sample($catalog, $journalFilter);

		$this->arResult['filter']['fields'] = $this->getFilterFields(
			$templateId,
			$this->service->activityOptions($catalog, $sample),
		);
		$this->arResult['warnings'] = $this->service->warnings($journalFilter, $sample);

		if ($sample === null)
		{
			$this->arResult['state'] = self::STATE_NOT_SAMPLED;

			return;
		}

		$this->arResult['processCount'] = $sample->processCount;
		$this->arResult['oldestStarted'] = $sample->oldestStarted;
		if (!$sample->records)
		{
			$this->arResult['state'] = self::STATE_EMPTY;
			$this->arResult['navigation']->setCurrentPage(1);

			return;
		}

		$this->arResult['state'] = self::STATE_READY;
		$this->fillLists($catalog, $sample);
	}

	/**
	 * An entry from the product comes in the body of a POST with a valid sessid, so that a link to the same
	 * address neither samples the journal nor switches the preset of the filter.
	 */
	private function isEntry(): bool
	{
		return $this->request->getPost(TemplateJournalProvider::ENTRY_PARAM) === 'Y' && check_bitrix_sessid();
	}

	/**
	 * Makes the errors preset current in the session only, as main.ui.filter keeps it; nothing is saved. The preset
	 * comes as the page declares it, whatever the user saved under its name: its values go to the session as
	 * additional fields of the preset, which main.ui.filter lays over the saved ones, and a saved field the page
	 * does not declare is emptied there. A preset the user deleted has no values, and the journal filter falls
	 * back to its defaults.
	 */
	private function enterPreset(Filter\Options $filterOptions): void
	{
		$saved = $filterOptions->getFilterSettings(self::PRESET_DEFAULT)['fields'] ?? null;
		if (!is_array($saved))
		{
			$filterOptions->setFilterSettings(self::PRESET_DEFAULT, ['fields' => []], true, false);

			return;
		}

		$declared = $this->getPresets()[self::PRESET_DEFAULT]['fields'];
		$filterOptions->setFilterSettings(self::PRESET_DEFAULT, [], true, false);
		$filterOptions->setAdditionalPresetFields(
			self::PRESET_DEFAULT,
			array_merge(array_fill_keys(array_keys($saved), ''), $declared),
		);
	}

	private function sample(?TemplateActivityCatalog $catalog, JournalFilter $filter): ?JournalSample
	{
		if (!check_bitrix_sessid())
		{
			return $this->service->cached($filter);
		}

		if ($this->request->get('journal_refresh') === 'Y')
		{
			return $this->service->apply($catalog, $filter, true);
		}

		if ($this->request->get('apply_filter') === 'Y' || $this->isEntry())
		{
			return $this->service->apply($catalog, $filter, false);
		}

		return $this->service->reload($catalog, $filter);
	}

	private function createJournalFilter(int $templateId, array $values): JournalFilter
	{
		$types = $values[self::FIELD_TYPE] ?? [];

		// A period left open ends with the current day and not with the current second, so that the cache key
		// of the sample stays the same between the apply and the next pages.
		$to = $this->readDate($values[self::FIELD_PERIOD . '_to'] ?? null)
			?? (new DateTime())->setTime(23, 59, 59)
		;

		return JournalFilter::create(
			$templateId,
			$this->readDate($values[self::FIELD_PERIOD . '_from'] ?? null),
			$to,
			is_array($types) ? $types : [$types],
			$this->readActivity($templateId, $values[self::FIELD_ACTIVITY] ?? null),
			new DateTime(),
		);
	}

	/**
	 * The filter is one for all templates, so an activity in it names the template it was picked for; an activity
	 * of another template, or one saved before it was named, is left out.
	 */
	private function readActivity(int $templateId, mixed $value): ?string
	{
		$prefix = $templateId . ':';
		if (!is_string($value) || !str_starts_with($value, $prefix))
		{
			return null;
		}

		$activity = substr($value, strlen($prefix));

		return $activity !== '' ? $activity : null;
	}

	/**
	 * The filter gives its dates in the time of the user: it moves them to the server time and then prints them
	 * with {@see DateTime::toString()}, which moves them back.
	 */
	private function readDate(mixed $value): ?DateTime
	{
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		try
		{
			return DateTime::createFromUserTime($value);
		}
		catch (\Bitrix\Main\ObjectException)
		{
			return null;
		}
	}

	private function fillLists(?TemplateActivityCatalog $catalog, JournalSample $sample): void
	{
		$records = [];
		foreach ($sample->records as $record)
		{
			$record['group'] = JournalSummaryBuilder::groupKey($record);
			$record['activity'] = $this->describeActivity($catalog, $record['actionName'], $record['actionTitle']);
			$records[] = $record;
		}

		$summary = (new JournalSummaryBuilder())->build($sample->records);

		/** @var PageNavigation $summaryNavigation */
		$summaryNavigation = $this->arResult['summaryNavigation'];
		$summaryNavigation->setRecordCount(count($summary));
		$summaryNavigation->setCurrentPage(min(
			$summaryNavigation->getCurrentPage(),
			max(1, $summaryNavigation->getPageCount()),
		));

		$this->arResult['summaryCount'] = count($summary);
		$this->arResult['summary'] = array_slice(
			$summary,
			$summaryNavigation->getOffset(),
			$summaryNavigation->getLimit(),
		);
		foreach ($this->arResult['summary'] as &$group)
		{
			$group['activity'] = $this->describeActivity($catalog, $group['actionName'], $group['actionTitle']);
		}
		unset($group);

		$groupKey = ($this->request->get('journal_refresh') === 'Y' || $this->request->get('apply_filter') === 'Y')
			? null
			: $this->request->get('journal_group')
		;
		if (is_string($groupKey) && $groupKey !== '')
		{
			$this->arResult['group'] = $groupKey;
			$this->arResult['groupInfo'] = $this->describeGroup($catalog, $summary, $groupKey);
			$records = array_values(array_filter(
				$records,
				static fn(array $record): bool => $record['group'] === $groupKey,
			));
		}

		/** @var PageNavigation $navigation */
		$navigation = $this->arResult['navigation'];
		$navigation->setRecordCount(count($records));
		$navigation->setCurrentPage(min(
			$navigation->getCurrentPage(),
			max(1, $navigation->getPageCount()),
		));

		$this->arResult['recordCount'] = count($records);
		$this->arResult['records'] = array_slice($records, $navigation->getOffset(), $navigation->getLimit());
	}

	/**
	 * The group is looked up in the whole summary: it may be on another page of it.
	 *
	 * @return array{key:string, note:string, activity:array}|null null - the summary has no such group
	 */
	private function describeGroup(?TemplateActivityCatalog $catalog, array $summary, string $groupKey): ?array
	{
		foreach ($summary as $group)
		{
			if ($group['key'] === $groupKey)
			{
				return [
					'key' => $group['key'],
					'note' => $group['note'],
					'activity' => $this->describeActivity($catalog, $group['actionName'], $group['actionTitle']),
				];
			}
		}

		return null;
	}

	/**
	 * @return array{name:string, title:string, type:string, missing:bool}
	 */
	private function describeActivity(?TemplateActivityCatalog $catalog, string $name, string $journalTitle): array
	{
		$activity = $catalog?->find($name);
		if ($activity)
		{
			return [
				'name' => $name,
				'title' => $activity->title,
				'type' => $activity->type,
				'missing' => false,
			];
		}

		return [
			'name' => $name,
			'title' => $journalTitle !== '' ? $journalTitle : $name,
			'type' => '',
			'missing' => true,
		];
	}

	private function createNavigation(string $gridId): PageNavigation
	{
		$navParams = (new Grid\Options($gridId))->GetNavParams(['nPageSize' => self::DEFAULT_PAGE_SIZE]);

		$navigation = new PageNavigation($gridId);
		$navigation
			->setPageSize((int)$navParams['nPageSize'])
			->allowAllRecords(false)
			->initFromUri()
		;

		if ($this->request->get('clear_nav') === 'Y')
		{
			$navigation->setCurrentPage(1);
		}

		return $navigation;
	}

	private function getPresets(): array
	{
		return [
			self::PRESET_DEFAULT => [
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_JOURNAL_PRESET_ERRORS'),
				'default' => true,
				'fields' => [
					self::FIELD_PERIOD . '_datesel' => Filter\DateType::LAST_7_DAYS,
					self::FIELD_TYPE => [(string)\CBPTrackingType::Error],
				],
			],
		];
	}

	/**
	 * @param list<array{value:string, title:string, type:string, missing:bool}> $activityOptions
	 *     {@see TemplateJournalService::activityOptions()}
	 */
	private function getFilterFields(int $templateId, array $activityOptions): array
	{
		return [
			self::FIELD_PERIOD => [
				'id' => self::FIELD_PERIOD,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_JOURNAL_FILTER_PERIOD'),
				'type' => 'date',
				'time' => true,
				'default' => true,
			],
			self::FIELD_ACTIVITY => [
				'id' => self::FIELD_ACTIVITY,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_JOURNAL_FILTER_ACTIVITY'),
				'type' => 'list',
				'items' => $this->getActivityItems($templateId, $activityOptions),
				'default' => true,
			],
			self::FIELD_TYPE => [
				'id' => self::FIELD_TYPE,
				'name' => Loc::getMessage('BIZPROC_TEMPLATE_JOURNAL_FILTER_TYPE'),
				'type' => 'list',
				'items' => $this->getRecordTypeTitles(),
				'params' => ['multiple' => 'Y'],
				'default' => true,
			],
		];
	}

	/**
	 * The activities grouped by their type: "all of the type" goes first and its activities follow it, the
	 * names the current version of the template does not know go last. Every value names the template,
	 * {@see readActivity()}.
	 */
	private function getActivityItems(int $templateId, array $activityOptions): array
	{
		$prefix = $templateId . ':';
		$typeOptions = [];
		$namesByType = [];
		$missingOptions = [];

		foreach ($activityOptions as $option)
		{
			if ($option['missing'])
			{
				$missingOptions[] = $option;
			}
			elseif (str_starts_with($option['value'], 'type:'))
			{
				$typeOptions[mb_strtolower($option['type'])] = $option;
			}
			else
			{
				$namesByType[mb_strtolower($option['type'])][] = $option;
			}
		}

		$items = ['' => Loc::getMessage('BIZPROC_TEMPLATE_JOURNAL_FILTER_ACTIVITY_ANY')];
		foreach ($typeOptions as $typeKey => $typeOption)
		{
			$items[$prefix . $typeOption['value']] = Loc::getMessage(
				'BIZPROC_TEMPLATE_JOURNAL_FILTER_ACTIVITY_ALL_OF_TYPE',
				['#TYPE#' => $typeOption['type']],
			);

			foreach ($namesByType[$typeKey] ?? [] as $option)
			{
				$items[$prefix . $option['value']] = $this->getActivityItemTitle($option);
			}
		}

		foreach ($missingOptions as $option)
		{
			$items[$prefix . $option['value']] = Loc::getMessage(
				'BIZPROC_TEMPLATE_JOURNAL_FILTER_ACTIVITY_MISSING',
				['#ACTIVITY#' => $this->getActivityItemTitle($option)],
			);
		}

		return $items;
	}

	private function getActivityItemTitle(array $option): string
	{
		$name = substr($option['value'], strlen('name:'));

		return $option['title'] === $name ? $name : sprintf('%s (%s)', $option['title'], $name);
	}

	/**
	 * @return array<int, string> record type => its title
	 */
	private function getRecordTypeTitles(): array
	{
		$titles = [];
		foreach (self::RECORD_TYPES as $type)
		{
			$titles[$type] = (string)Loc::getMessage('BIZPROC_TEMPLATE_JOURNAL_RECORD_TYPE_' . $type);
		}

		return $titles;
	}
}
