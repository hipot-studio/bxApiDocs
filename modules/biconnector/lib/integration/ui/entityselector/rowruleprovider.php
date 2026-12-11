<?php

namespace Bitrix\BIConnector\Integration\UI\EntitySelector;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleProvider as RowRuleListProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\EntityError;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use Bitrix\UI\EntitySelector\Tab;

/**
 * Row rules of one table of BI Builder for a cell of the rights matrix; the `tableCode` option names the table.
 */
class RowRuleProvider extends BaseProvider
{
	public const ENTITY_ID = 'biconnector-row-rule';
	public const ERROR_LOAD_FAILED = 'ROW_RULE_LOAD_FAILED';

	private const TAB_ID = 'rules';
	// The search goes by the field code in the database: a rule beyond the first pages of the list is found too.
	private const SEARCH_LIMIT = 100;
	// A cell holds 10 rules at most (CellRuleService::MAX_RULES_PER_CELL): no request reads more of them by id.
	private const MAX_IDS = 10;

	private readonly RowRuleListProvider $rules;
	private readonly \Closure $tableRightsChecker;

	/**
	 * @param array $options Options of the dialog: `tableCode` - the table whose rules are offered; `selectedOnly` -
	 *     the dialog only reads the texts of the rules of the cell, without the list of the table.
	 * @param RowRuleListProvider|null $rules
	 * @param callable|null $canEditTableRights Whether the current user sets up the rights on tables.
	 */
	public function __construct(
		array $options = [],
		?RowRuleListProvider $rules = null,
		?callable $canEditTableRights = null,
	)
	{
		parent::__construct();

		$this->rules = $rules ?? new RowRuleListProvider();
		$this->tableRightsChecker = $canEditTableRights !== null
			? \Closure::fromCallable($canEditTableRights)
			: self::canEditTableRights(...)
		;

		$tableCode = $options['tableCode'] ?? null;
		$this->options['tableCode'] = is_string($tableCode) ? $tableCode : '';
		$this->options['selectedOnly'] = ($options['selectedOnly'] ?? false) === true;
	}

	/**
	 * Rules are assigned to cells by whoever sets up the rights on tables.
	 */
	public function isAvailable(): bool
	{
		return Feature::isRowRulesEnabled() && ($this->tableRightsChecker)();
	}

	private static function canEditTableRights(): bool
	{
		return AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS);
	}

	public function fillDialog(Dialog $dialog): void
	{
		if ($this->getOption('selectedOnly', false) === true)
		{
			$this->fillSelectedRules($dialog, []);

			return;
		}

		$rules = $this->loadRules($dialog);
		$dialog->addItems($this->makeItems($rules));
		$this->fillSelectedRules($dialog, array_column($rules, 'id'));
		$dialog->addTab(new Tab([
			'id' => self::TAB_ID,
			'title' => Loc::getMessage('BICONNECTOR_ROW_RULE_PROVIDER_TAB_LABEL'),
		]));
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$query = trim($searchQuery->getQuery());
		$tableCode = $this->getTableCode();
		if ($query === '' || $tableCode === '')
		{
			$dialog->addItems($this->makeItems($this->loadRules($dialog)));

			return;
		}

		$rules = $this->load(
			fn(): array => $this->rules->searchByField($tableCode, $query, self::SEARCH_LIMIT),
			$dialog,
		);
		$dialog->addItems($this->makeItems($rules ?? []));
	}

	public function getItems(array $ids): array
	{
		return $this->makeItems($this->loadRulesById($ids, null));
	}

	/**
	 * The rules of the cell that the list of the table has not given are read here, with the dialog at hand: a failed
	 * read reaches the client as an error of the entity, so the rule is kept rather than taken for a deleted one.
	 * A rule that is not there, or is of another table, comes back hidden, as the dialog does for the preselected.
	 *
	 * @param int[] $loadedIds Rules already added to the dialog.
	 */
	private function fillSelectedRules(Dialog $dialog, array $loadedIds): void
	{
		// the list has failed: the error is reported already, the dialog reads the selected rules on its own
		if ($dialog->getErrors()->getEntityErrors(self::ENTITY_ID) !== [])
		{
			return;
		}

		$loaded = array_flip(array_map('intval', $loadedIds));
		$ids = [];
		foreach ($dialog->getPreselectedCollection()->getEntityItems(self::ENTITY_ID) as $preselectedItem)
		{
			$id = (int)$preselectedItem->getId();
			if (!isset($loaded[$id]))
			{
				$ids[] = $id;
			}
		}

		if ($ids === [])
		{
			return;
		}

		$found = [];
		foreach ($this->makeItems($this->loadRulesById($ids, $dialog)) as $item)
		{
			$found[(int)$item->getId()] = $item;
		}

		foreach ($ids as $id)
		{
			$dialog->addItem($found[$id] ?? Dialog::createHiddenItem($id, self::ENTITY_ID));
		}
	}

	/**
	 * @param array $ids
	 * @param Dialog|null $dialog Gets the error of a failed read.
	 *
	 * @return array[] Models of the rules of the table among the ids.
	 */
	private function loadRulesById(array $ids, ?Dialog $dialog): array
	{
		$tableCode = $this->getTableCode();
		if ($tableCode === '')
		{
			return [];
		}

		$ids = array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0);
		$ids = array_slice($ids, 0, self::MAX_IDS);

		if ($ids === [])
		{
			return [];
		}

		$found = $this->load(fn(): array => $this->rules->getByIds($ids), $dialog) ?? [];

		return array_values(array_filter(
			$found,
			static fn(array $rule): bool => ($rule['tableCode'] ?? null) === $tableCode,
		));
	}

	private function getTableCode(): string
	{
		return (string)$this->getOption('tableCode', '');
	}

	/**
	 * @return array[] Models of the rules of the table, by id.
	 */
	private function loadRules(?Dialog $dialog): array
	{
		$tableCode = $this->getTableCode();
		// a filter without a table would give the rules of all tables
		if ($tableCode === '')
		{
			return [];
		}

		return $this->load(fn(): array => $this->rules->getTableRules($tableCode), $dialog) ?? [];
	}

	/**
	 * @param array[] $rules
	 *
	 * @return Item[]
	 */
	private function makeItems(array $rules): array
	{
		$items = [];
		foreach ($rules as $rule)
		{
			$customData = ['fieldCode' => (string)$rule['fieldCode']];
			// the code of the field is by the text; what the rule is for is told by the sign the dialog puts
			// at the end of the line
			$description = is_string($rule['description'] ?? null) ? trim($rule['description']) : '';
			if ($description !== '')
			{
				$customData['description'] = $description;
			}

			$items[] = new Item([
				'id' => (int)$rule['id'],
				'entityId' => self::ENTITY_ID,
				'title' => $this->rules->getText($rule),
				'caption' => (string)$rule['fieldCode'],
				'tabs' => self::TAB_ID,
				'saveable' => false,
				'customData' => $customData,
			]);
		}

		return $items;
	}

	/**
	 * Runs a read of the rules; an unexpected failure goes to the log and, when there is a dialog, to its errors.
	 *
	 * @return mixed The value of the work, null when it failed.
	 */
	private function load(callable $work, ?Dialog $dialog): mixed
	{
		try
		{
			return $work();
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$dialog?->addError(new EntityError(
				self::ENTITY_ID,
				(string)Loc::getMessage('BICONNECTOR_ROW_RULE_PROVIDER_ERROR_LOAD_FAILED'),
				self::ERROR_LOAD_FAILED,
			));

			return null;
		}
	}
}
