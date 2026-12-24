<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\UI\Filter;
use Bitrix\Mail\Internals\MailContactMailboxTable;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Features\AddressBookTouchesFeature;
use Bitrix\Mail\Public\Service\AddressBook\ContactVisibility;

/**
 * Class AddressBookComponent
 */
class AddressBookComponent extends CBitrixComponent implements Controllerable
{
	public function configureActions(): array
	{
		return [];
	}

	protected $rowsCount = 20;

	private function getRowsCount(): int
	{
		return $this->rowsCount;
	}

	protected $gridId = 'MAIL_ADDRESSBOOK_LIST';

	private const FILTER_PRESET_COLLECTED = 'collected';
	private const FILTER_STATUS_ALL = 'ALL';
	private const FILTER_FIELD_MAILBOX = 'MAILBOX';

	/** The user option listing the filter fields already added to the saved default filter of the user. */
	private const FILTER_FIELDS_MARKER = 'addressbook_filter_fields';
	/** Default filter fields that came after users could have saved the filter. */
	private const APPENDED_FILTER_FIELDS = ['STATUS', self::FILTER_FIELD_MAILBOX];

	/** @var array<int, string>|null Names of the mailboxes available to the user, by id. */
	private ?array $availableMailboxes = null;

	private function canEdit(): bool
	{
		global $USER;
		if (!(is_object($USER) && $USER->IsAuthorized()))
		{
			return false;
		}

		return true;
	}

	private function getDataFilter(): array
	{
		$filterOptions = new Filter\Options($this->gridId, $this->arResult['FILTER_PRESETS']);
		$requestFilter = $filterOptions->getFilter($this->arResult['FILTER']);
		$searchString = $filterOptions->getSearchString();

		global $USER;
		$userId = (is_object($USER) && $USER->IsAuthorized()) ? (int)$USER->getId() : 0;

		return $this->buildDataFilter($requestFilter, (string)$searchString, $userId);
	}

	private function buildDataFilter(array $requestFilter, string $searchString, int $userId): array
	{
		$filter = [];
		if (isset($requestFilter['NAME']) && $requestFilter['NAME'])
		{
			$filter['NAME'] = "%".$requestFilter['NAME']."%";
		}
		if (isset($requestFilter['EMAIL']) && $requestFilter['EMAIL'])
		{
			$filter['EMAIL'] = "%".$requestFilter['EMAIL']."%";
		}

		if ($userId > 0)
		{
			$filter[] = [
				'USER_ID' => $userId,
			];
		}

		$mailboxIds = $this->getRequestedMailboxIds($requestFilter, $userId);
		if ($mailboxIds !== null)
		{
			// The legacy filter of getList takes a subquery as an expression; the query holds integer ids only.
			$filter['@ID'] = $mailboxIds === []
				? [0]
				: new SqlExpression(
					MailContactMailboxTable::query()
						->setSelect(['CONTACT_ID'])
						->where('USER_ID', $userId)
						->whereIn('MAILBOX_ID', $mailboxIds)
						->getQuery()
				)
			;
		}

		$status = $this->getRequestedStatus($requestFilter);
		if ($status === MailContactTable::STATUS_ACTIVE)
		{
			$filter['@STATUS'] = ContactVisibility::visibleStatuses();
		}
		elseif ($status === MailContactTable::STATUS_COLLECTED)
		{
			$filter['=STATUS'] = $status;
		}

		if ($searchString)
		{
			// A chosen status already decides which contacts are shown, so the search looks in all of them.
			$filter[] = ($status === null && ContactVisibility::isEnabled())
				? ContactVisibility::searchFilter($searchString)
				: [
					'LOGIC' => 'OR',
					'NAME' => "%".$searchString."%",
					'EMAIL' => "%".$searchString."%",
				]
			;
		}
		elseif ($status === null)
		{
			$filter = array_merge($filter, ContactVisibility::listFilter());
		}

		return $filter;
	}

	private function getRequestedStatus(array $requestFilter): ?string
	{
		if (!ContactVisibility::isEnabled())
		{
			return null;
		}

		$status = $requestFilter['STATUS'] ?? null;
		$statuses = [self::FILTER_STATUS_ALL, MailContactTable::STATUS_ACTIVE, MailContactTable::STATUS_COLLECTED];

		return is_string($status) && in_array($status, $statuses, true) ? $status : null;
	}

	/**
	 * @return int[]|null The chosen mailboxes the user may open; null when none is chosen. A mailbox the user has no
	 *                    access to is dropped, so choosing only such ones leaves an empty list.
	 */
	private function getRequestedMailboxIds(array $requestFilter, int $userId): ?array
	{
		if ($userId <= 0 || !ContactVisibility::isEnabled())
		{
			return null;
		}

		$requested = $requestFilter[self::FILTER_FIELD_MAILBOX] ?? null;
		if ($requested === null || $requested === '' || $requested === [])
		{
			return null;
		}

		$requested = array_map('intval', is_array($requested) ? $requested : [$requested]);

		return array_values(array_intersect(array_keys($this->getAvailableMailboxes($userId)), $requested));
	}

	/**
	 * @return array<int, string>
	 */
	private function getAvailableMailboxes(int $userId): array
	{
		if ($this->availableMailboxes === null)
		{
			$this->availableMailboxes = [];
			foreach (MailboxTable::getUserMailboxes($userId) as $mailbox)
			{
				$name = trim((string)($mailbox['NAME'] ?? ''));
				$this->availableMailboxes[(int)$mailbox['ID']] = $name !== '' ? $name : (string)($mailbox['EMAIL'] ?? '');
			}
		}

		return $this->availableMailboxes;
	}

	private function setUiFilter()
	{
		$this->arResult['FILTER'] = [
			[
				'id' => "NAME",
				'name' => Loc::getMessage('MAIL_ADDRESSBOOK_LIST_COLUMN_NAME'),
				'default' => true,
			],
			[
				'id' => "EMAIL",
				'name' => Loc::getMessage('MAIL_ADDRESSBOOK_LIST_COLUMN_EMAIL'),
				'default' => true,
			],
		];
		$this->arResult['FILTER_PRESETS'] = [];

		if (!ContactVisibility::isEnabled())
		{
			return;
		}

		$this->arResult['FILTER'][] = [
			'id' => 'STATUS',
			'name' => Loc::getMessage('MAIL_ADDRESSBOOK_FILTER_FIELD_STATUS'),
			'type' => 'list',
			'items' => [
				self::FILTER_STATUS_ALL => Loc::getMessage('MAIL_ADDRESSBOOK_FILTER_STATUS_ALL'),
				MailContactTable::STATUS_ACTIVE => Loc::getMessage('MAIL_ADDRESSBOOK_FILTER_STATUS_ACTIVE'),
				MailContactTable::STATUS_COLLECTED => Loc::getMessage('MAIL_ADDRESSBOOK_FILTER_STATUS_COLLECTED'),
			],
			'params' => ['multiple' => 'N'],
			'default' => true,
		];
		global $USER;
		$userId = (is_object($USER) && $USER->IsAuthorized()) ? (int)$USER->getId() : 0;
		if ($userId > 0)
		{
			$this->arResult['FILTER'][] = [
				'id' => self::FILTER_FIELD_MAILBOX,
				'name' => Loc::getMessage('MAIL_ADDRESSBOOK_FILTER_FIELD_MAILBOX'),
				'type' => 'list',
				'items' => $this->getAvailableMailboxes($userId),
				'params' => ['multiple' => 'Y'],
				'default' => true,
			];
		}

		$this->arResult['FILTER_PRESETS'] = [
			self::FILTER_PRESET_COLLECTED => [
				'name' => Loc::getMessage('MAIL_ADDRESSBOOK_FILTER_PRESET_COLLECTED'),
				'fields' => ['STATUS' => MailContactTable::STATUS_COLLECTED],
				'default' => false,
			],
		];
	}

	/**
	 * main.ui.filter shows the saved fields of the default filter rather than the default fields of the definition,
	 * so a user who saved the filter before a field appeared would never see it. Such a field joins the saved
	 * default filter once per user: a field the user removes later stays removed. The values are kept.
	 */
	private function appendNewFieldsToSavedFilter(int $userId): void
	{
		if ($userId <= 0 || !ContactVisibility::isEnabled() || !Filter\Options::hasOptions($this->gridId))
		{
			return;
		}

		$definedFieldIds = array_column($this->arResult['FILTER'], 'id');
		$markedFieldIds = CUserOptions::GetOption('mail', self::FILTER_FIELDS_MARKER, [], $userId);
		$markedFieldIds = is_array($markedFieldIds) ? array_values(array_filter($markedFieldIds, 'is_string')) : [];
		$pendingFieldIds = array_values(array_diff(
			array_intersect(self::APPENDED_FILTER_FIELDS, $definedFieldIds),
			$markedFieldIds,
		));
		if ($pendingFieldIds === [])
		{
			return;
		}

		$filterOptions = new Filter\Options($this->gridId, $this->arResult['FILTER_PRESETS']);
		$defaultFilter = $filterOptions->getFilterSettings(Filter\Options::DEFAULT_FILTER);
		if (is_array($defaultFilter))
		{
			$rows = $this->getPresetRows($defaultFilter);
			$missingRows = array_values(array_diff($pendingFieldIds, $rows));
			if ($missingRows !== [])
			{
				// setFilterSettings() would clear the values saved for the default filter
				$filterOptions->setFilterRows(Filter\Options::DEFAULT_FILTER, implode(',', [...$rows, ...$missingRows]));
				$filterOptions->save();
			}
		}

		CUserOptions::SetOption(
			'mail',
			self::FILTER_FIELDS_MARKER,
			array_values(array_unique([...$markedFieldIds, ...$pendingFieldIds])),
			false,
			$userId,
		);
	}

	/**
	 * The fields of the form of a saved preset, read the way main.ui.filter does.
	 *
	 * @return string[]
	 */
	private function getPresetRows(array $preset): array
	{
		if (is_string($preset['filter_rows'] ?? null) && $preset['filter_rows'] !== '')
		{
			return explode(',', $preset['filter_rows']);
		}

		$fields = is_array($preset['fields'] ?? null) ? $preset['fields'] : [];

		return array_values(Filter\Options::getRowsFromFields($fields));
	}

	private function setColumns()
	{
		$this->arResult['COLUMNS'] = [
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('MAIL_ADDRESSBOOK_LIST_COLUMN_NAME'),
				'sort' => 'NAME',
				'default' => true,
				'editable' => false
			],
			[
				'id' => 'EMAIL',
				'name' => Loc::getMessage('MAIL_ADDRESSBOOK_LIST_COLUMN_EMAIL'),
				'sort' => 'EMAIL',
				'default' => true,
				'editable' => false
			],
		];
	}

	private function setRows($gridSorting)
	{
		$pageNavigationObject = new PageNavigation("page");
		$pageNavigationObject->allowAllRecords(true)->setPageSize($this->getRowsCount())->initFromUri();

		$list = MailContactTable::getList(
			[
				'offset' => $pageNavigationObject->getOffset(),
				'limit' => $pageNavigationObject->getLimit(),
				'filter' => $this->getDataFilter(),
				'order' => $gridSorting,
				'select' => ['ID', 'NAME', 'EMAIL'],
				'count_total' => true,
			]
		);

		$count = $list->getCount();
		$this->arResult['ROWS_COUNT'] = $count;
		$pageNavigationObject->setRecordCount($count);
		$this->arResult['NAV_OBJECT'] = $pageNavigationObject;
		$this->arResult['ROWS'] = $list->fetchAll();
	}

	/**
	 * @return false|mixed|null
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function executeComponent()
	{
		global $USER;

		$this->arResult['canEdit'] = $this->canEdit();
		$this->arResult['IS_AUTHORIZED'] = true;
		$this->arResult['FILTER_ID'] = $this->gridId;
		$this->arResult['GRID_ID'] = $this->gridId;

		if (!Loader::includeModule('mail'))
		{
			return false;
		}

		$this->setUiFilter();

		if (!(is_object($USER) && $USER->IsAuthorized()))
		{
			$this->arResult['IS_AUTHORIZED'] = false;
			$this->includeComponentTemplate();

			return false;
		}

		AddressBookTouchesFeature::bindRecountIfMissing();
		$this->appendNewFieldsToSavedFilter((int)$USER->GetID());
		$this->processGridRequests($this->arResult['GRID_ID']);
		$this->setColumns();

		$gridOptions = new \Bitrix\Main\Grid\Options($this->arResult['GRID_ID']);
		$gridSorting = $gridOptions->getSorting(
			["sort" => ["NAME" => "ASC"]]
		);
		$this->arResult['SORT'] = $gridSorting['sort'];

		$this->setRows($this->arResult['SORT']);
		$this->includeComponentTemplate();
	}

	/**
	 * @throws Exception
	 */
	private function removeContacts($idSet)
	{
		$addressBookController = new Bitrix\Mail\Controller\AddressBook();
		$addressBookController->setCurrentUser(CurrentUser::get());
		$addressBookController->removeContactsAction($idSet);
	}

	private function processGridRequests($gridId)
	{
		$request = $this->request;
		$postAction = 'action_button_'.$gridId;
		if ($request->isPost() && $request->getPost($postAction) && check_bitrix_sessid())
		{
			if ($request->getPost($postAction) == 'delete')
			{
				if ($request->getPost('ID'))
				{
					$this->removeContacts($request->getPost('ID'));
				}
			}
		}
	}
}