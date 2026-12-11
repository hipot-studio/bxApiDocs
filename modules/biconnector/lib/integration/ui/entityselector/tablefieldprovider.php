<?php

namespace Bitrix\BIConnector\Integration\UI\EntitySelector;

use Bitrix\BIConnector\Access\Service\TableLinkAccess;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleAccessProvider;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleFieldProvider;
use Bitrix\BIConnector\Public\Provider\TableLink\TableLinkEditorProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\EntityError;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use Bitrix\UI\EntitySelector\Tab;

/**
 * Fields of one table of BI Builder with their type and kind; the `tableCode` option names the table.
 *
 * The custom data of an item carries what the popup needs to offer the values: the type and the kind of the field,
 * the employee field a department belongs to and the tokens of the kind.
 *
 * The option `tableLink` turns it into a selector of the window of a link, only under the flag of the links and
 * the right to read them: `{role: 'field'}` offers the fields of the table a link can stand on, `{role: 'key',
 * childTableCode}` the keys of the table as the parent of the child table. Their custom data carries what the
 * window shows of a field instead of what a rule needs.
 */
class TableFieldProvider extends BaseProvider
{
	public const ENTITY_ID = 'biconnector-table-field';
	public const ERROR_LOAD_FAILED = 'ROW_RULE_LOAD_FAILED';

	private const ICON_SET_PATH = '/bitrix/js/ui/icon-set/outline/dist/images/';
	public const PERSON_FIELD_ICON = self::ICON_SET_PATH . 'person.svg';
	public const DATE_FIELD_ICON = self::ICON_SET_PATH . 'calendar.svg';
	public const NUMBER_FIELD_ICON = self::ICON_SET_PATH . 'digits123.svg';
	public const TEXT_FIELD_ICON = self::ICON_SET_PATH . 'text.svg';
	private const DATE_TYPES = ['date', 'datetime'];
	private const NUMBER_TYPES = ['int', 'double'];
	// the icons of the set are bare glyphs: a round plate keeps them apart from the text, as an avatar is
	private const ICON_AVATAR_OPTIONS = [
		'bgColor' => 'var(--ui-color-base-05)',
		'bgSize' => '20px',
		'borderRadius' => '50%',
	];
	private const TAB_ID = 'fields';
	private const LINK_ROLE_FIELD = 'field';
	private const LINK_ROLE_KEY = 'key';

	private readonly RowRuleFieldProvider $catalog;
	private readonly RowRuleAccessProvider $accessProvider;
	private readonly TableLinkEditorProvider $tableLinks;
	private readonly TableLinkAccess $tableLinkAccess;
	/** @var array{role: string, childTableCode: string}|null */
	private readonly ?array $tableLink;

	/**
	 * @param array $options Options of the dialog: `tableCode` - the table whose fields are offered.
	 * @param RowRuleFieldProvider|null $catalog
	 * @param RowRuleAccessProvider|null $accessProvider
	 * @param TableLinkEditorProvider|null $tableLinks
	 * @param TableLinkAccess|null $tableLinkAccess
	 */
	public function __construct(
		array $options = [],
		?RowRuleFieldProvider $catalog = null,
		?RowRuleAccessProvider $accessProvider = null,
		?TableLinkEditorProvider $tableLinks = null,
		?TableLinkAccess $tableLinkAccess = null,
	)
	{
		parent::__construct();

		$this->catalog = $catalog ?? new RowRuleFieldProvider();
		$this->accessProvider = $accessProvider ?? new RowRuleAccessProvider();
		$this->tableLinks = $tableLinks ?? new TableLinkEditorProvider();
		$this->tableLinkAccess = $tableLinkAccess ?? new TableLinkAccess();

		$this->tableLink = self::readTableLinkOption($options['tableLink'] ?? null);
		if ($this->tableLink !== null)
		{
			$this->options['tableLink'] = $this->tableLink;
		}

		$tableCode = $options['tableCode'] ?? null;
		$this->options['tableCode'] = is_string($tableCode) ? $tableCode : '';
	}

	/**
	 * The fields serve the row rules alone.
	 */
	public function isAvailable(): bool
	{
		if ($this->tableLink !== null)
		{
			// The selectors have no pre-filter to ask the flag of the links before.
			return Feature::isTableLinksEnabled()
				&& $this->tableLinkAccess->canReadInSelector((int)CurrentUser::get()->getId())
			;
		}

		return $this->accessProvider->canManage((int)CurrentUser::get()->getId());
	}

	/**
	 * @return array{role: string, childTableCode: string}|null Null - no link option: the fields of the row rules.
	 */
	private static function readTableLinkOption(mixed $option): ?array
	{
		if (!is_array($option))
		{
			return null;
		}

		$role = $option['role'] ?? null;
		$childTableCode = $option['childTableCode'] ?? null;

		return [
			'role' => $role === self::LINK_ROLE_KEY ? self::LINK_ROLE_KEY : self::LINK_ROLE_FIELD,
			'childTableCode' => is_string($childTableCode) ? $childTableCode : '',
		];
	}

	public function fillDialog(Dialog $dialog): void
	{
		$dialog->addItems($this->makeItems($this->loadFields($dialog)));
		$dialog->addTab(new Tab([
			'id' => self::TAB_ID,
			'title' => Loc::getMessage('BICONNECTOR_TABLE_FIELD_PROVIDER_TAB_LABEL'),
		]));
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$query = $searchQuery->getQuery();
		$found = array_filter(
			$this->loadFields($dialog),
			static fn(array $field): bool => self::matches($query, $field['name'], $field['code']),
		);

		$dialog->addItems($this->makeItems($found));
	}

	public function getItems(array $ids): array
	{
		$codes = array_flip(array_map('strval', $ids));
		$requested = array_filter(
			$this->loadFields(null),
			static fn(array $field): bool => isset($codes[$field['code']]),
		);

		return $this->makeItems($requested);
	}

	/**
	 * @return array{
	 *     code: string,
	 *     name: string,
	 *     type: string,
	 *     kind: string,
	 *     ownerField: ?string,
	 *     tokens: array,
	 *     isSingleValue: bool,
	 *     isPerson: bool,
	 * }[]
	 *     In the order of the table description.
	 */
	private function loadFields(?Dialog $dialog): array
	{
		$tableCode = (string)$this->getOption('tableCode', '');
		if ($this->tableLink !== null)
		{
			return $this->loadLinkFields($tableCode, $dialog);
		}

		$result = $this->load(fn(): Result => $this->catalog->getFields($tableCode), $dialog);
		if (!$result instanceof Result)
		{
			return [];
		}

		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$dialog?->addError(new EntityError(self::ENTITY_ID, $error->getMessage(), $error->getCode()));
			}

			return [];
		}

		return $result->getData()['fields'];
	}

	/**
	 * The fields of the window of a link, by the rules of the link service: a field the link cannot stand on is
	 * not offered.
	 *
	 * @return array{code: string, name: string, type: string, isPerson: bool, customData: array}[]
	 */
	private function loadLinkFields(string $tableCode, ?Dialog $dialog): array
	{
		if ($this->tableLink['role'] === self::LINK_ROLE_FIELD)
		{
			$fields = $this->load(fn(): array => $this->tableLinks->getLinkFields($tableCode), $dialog) ?? [];

			return array_map(
				static fn(array $field): array => [
					...$field,
					'customData' => [
						'type' => $field['type'],
						'typeName' => $field['typeName'],
						'isUnique' => $field['isUnique'],
						'ownerTypeField' => $field['ownerTypeField'],
						'ownerTypeFieldName' => $field['ownerTypeFieldName'],
					],
				],
				$fields,
			);
		}

		$childTableCode = $this->tableLink['childTableCode'];
		$result = $this->load(fn(): Result => $this->tableLinks->getParentKeys($tableCode, $childTableCode), $dialog);
		if (!$result instanceof Result)
		{
			return [];
		}

		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$dialog?->addError(new EntityError(self::ENTITY_ID, $error->getMessage(), $error->getCode()));
			}

			return [];
		}

		$data = $result->getData();
		$keys = [];
		foreach ($data['keys'] as $key)
		{
			if (!$key['compatible'])
			{
				continue;
			}

			$keys[] = [
				...$key,
				'customData' => [
					'type' => $key['type'],
					'typeName' => $key['typeName'],
					'isUnique' => $key['isUnique'],
					'isDefault' => $key['code'] === $data['defaultKey'],
				],
			];
		}

		return $keys;
	}

	/**
	 * @return Item[]
	 */
	private function makeItems(array $fields): array
	{
		$items = [];
		foreach ($fields as $field)
		{
			$items[] = new Item([
				'id' => $field['code'],
				'avatar' => self::getIconOf($field),
				'avatarOptions' => self::ICON_AVATAR_OPTIONS,
				'entityId' => self::ENTITY_ID,
				'title' => $field['name'],
				'subtitle' => $field['code'],
				'tabs' => self::TAB_ID,
				'saveable' => false,
				'customData' => $field['customData'] ?? [
					'type' => $field['type'],
					'kind' => $field['kind'],
					'ownerField' => $field['ownerField'],
					'tokens' => $field['tokens'],
					'isSingleValue' => $field['isSingleValue'],
					'isPerson' => $field['isPerson'],
				],
			]);
		}

		return $items;
	}

	/**
	 * An employee column is marked by a person, a column of dates by a calendar, a column of numbers by digits;
	 * any other column by text, so every column looks alike. The icons are the ones of ui.icon-set.
	 */
	private static function getIconOf(array $field): string
	{
		return match (true)
		{
			(bool)$field['isPerson'] => self::PERSON_FIELD_ICON,
			in_array($field['type'], self::DATE_TYPES, true) => self::DATE_FIELD_ICON,
			in_array($field['type'], self::NUMBER_TYPES, true) => self::NUMBER_FIELD_ICON,
			default => self::TEXT_FIELD_ICON,
		};
	}

	/**
	 * Runs a read of the catalog; an unexpected failure goes to the log and, when there is a dialog, to its errors.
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
				(string)Loc::getMessage('BICONNECTOR_TABLE_FIELD_PROVIDER_ERROR_LOAD_FAILED'),
				self::ERROR_LOAD_FAILED,
			));

			return null;
		}
	}

	/**
	 * @param string $query Text of the search.
	 * @param string ...$texts Name and code of an item.
	 */
	private static function matches(string $query, string ...$texts): bool
	{
		$query = mb_strtolower(trim($query));
		if ($query === '')
		{
			return true;
		}

		foreach ($texts as $text)
		{
			if (mb_strpos(mb_strtolower($text), $query) !== false)
			{
				return true;
			}
		}

		return false;
	}
}
