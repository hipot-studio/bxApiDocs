<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Errorable;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Filter\Options as FilterOptions;
use Bitrix\Main\Web\Uri;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\OfficeUnavailableFilter;
use Bitrix\StaffTrack\Infrastructure\Component\GridKit\Feed;
use Bitrix\StaffTrack\Public\Provider\OfficeAccessProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;

Loc::loadMessages(__FILE__);

class StaffTrackOfficeAccessComponent extends \CBitrixComponent implements Controllerable, Errorable
{
	public const GRID_ID = 'stafftrack_office_access_grid';
	public const FILTER_ID = 'stafftrack_office_access_filter';
	public const PAGE_PARAM = 'office-access-page';
	public const STATUS_REQUEST = 'request';
	public const STATUS_GRANTED = 'granted';
	public const PRESET_ATTENTION = 'attention';
	public const BULK_APPROVE = OfficeAccessProvider::BULK_APPROVE;
	public const BULK_REJECT = OfficeAccessProvider::BULK_REJECT;
	public const BULK_REVOKE = OfficeAccessProvider::BULK_REVOKE;

	private const OFFICE_ID_PARAM = 'officeId';
	private const MAX_PAGE = 200;
	private const CURSORS_SESSION_KEY = 'STAFFTRACK_OFFICE_ACCESS_GRANT_CURSORS';
	private const CURSOR_LISTS_LIMIT = 10;
	private const MODE_REQUEST = 'request';

	private int $userId = 0;
	private int $officeId = 0;
	private ?OfficeAccessProvider $provider = null;
	/** @var int[] */
	private array $excludedOfficeIds = [];
	private ErrorCollection $errorCollection;

	/**
	 * @param \CBitrixComponent|null $component
	 */
	public function __construct($component = null)
	{
		parent::__construct($component);

		$this->errorCollection = new ErrorCollection();
	}

	public function configureActions(): array
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return [];
		}

		return [
			'getSelection' => [
				'+prefilters' => [new OfficeUnavailableFilter($this->getAvailabilityProvider())],
			],
		];
	}

	/**
	 * @return Error[]
	 */
	public function getErrors(): array
	{
		return $this->errorCollection->toArray();
	}

	/**
	 * @param string $code
	 */
	public function getErrorByCode($code): ?Error
	{
		return $this->errorCollection->getErrorByCode($code);
	}

	/**
	 * @param array $arParams
	 */
	public function onPrepareComponentParams($arParams): array
	{
		$arParams = parent::onPrepareComponentParams($arParams);
		$arParams['OFFICE_ID'] = max(0, (int)($arParams['OFFICE_ID'] ?? 0));

		return $arParams;
	}

	public function executeComponent(): void
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return;
		}

		$this->userId = (int)CurrentUser::get()->getId();
		$this->officeId = (int)$this->arParams['OFFICE_ID'];

		$availability = $this->getAvailabilityProvider();
		if ($availability->isTariffLocked())
		{
			$this->arResult = ['OFFICE_ID' => $this->officeId];
			$this->includeComponentTemplate('tariff');

			return;
		}

		if (!$availability->isAccessible())
		{
			$this->showError('denied');

			return;
		}

		$result = $this->getProvider()->getSummary($this->officeId, $this->userId);
		if (!$result->isSuccess())
		{
			$this->showError($this->readErrorKind($result->getErrors()));

			return;
		}

		$this->arResult = $this->prepareResult($result->getData());
		$this->includeComponentTemplate();
	}

	/**
	 * @return array{
	 *     total: int,
	 *     truncated: bool,
	 *     members: list<array{id: int, actions: string[], revision: int}>,
	 * }|null
	 */
	public function getSelectionAction(int $officeId): ?array
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return null;
		}

		$this->userId = (int)CurrentUser::get()->getId();
		$this->officeId = max(0, $officeId);
		$filter = $this->readFilter();

		$result = $this->getProvider()->getSelection(
			$this->officeId,
			$this->userId,
			$filter['status'],
			$filter['query'],
		);
		if (!$result->isSuccess())
		{
			$this->errorCollection->add($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	private function prepareResult(array $state): array
	{
		$filter = $this->readFilter();
		$feed = $this->createFeed();
		$page = min(self::MAX_PAGE, $feed->getPage());
		$isRequestMode = $state['staffVisibility'] === self::MODE_REQUEST;

		$rows = [];
		$hasNextPage = false;
		if ($isRequestMode)
		{
			[$rows, $hasNextPage] = $this->readRows($filter, $page);
			if ($feed->rollBackIfEmpty(count($rows)))
			{
				$page = $feed->getPage();
				[$rows, $hasNextPage] = $this->readRows($filter, $page);
			}
		}

		return [
			'OFFICE_ID' => $this->officeId,
			'OFFICE_TITLE' => (string)$state['officeTitle'],
			'STAFF_VISIBILITY' => (string)$state['staffVisibility'],
			'IS_REQUEST_MODE' => $isRequestMode,
			'REQUESTS_COUNT' => (int)$state['requestsCount'],
			'GRANTS_COUNT' => (int)$state['grantsCount'],
			'ASSIGNED_COUNT' => (int)$state['assignedCount'],
			'ROWS' => $rows,
			'IS_FILTERED' => $filter['status'] !== '' || $filter['query'] !== '',
			'FILTER_STATUS' => $filter['status'],
			'CURRENT_PAGE' => $page,
			'FEED' => $feed,
			'ENABLE_NEXT_PAGE' => $hasNextPage,
			'FILTER_FIELDS' => $this->getFilterFields(),
			'FILTER_PRESETS' => $this->getFilterPresets(),
			'OFFICES' => $this->isGridReload() ? [] : $this->getOffices(),
			'EXCLUDED_OFFICE_IDS' => $this->excludedOfficeIds,
			'PATH_TO_USER' => $this->readProfilePath(),
		];
	}

	/**
	 * @param array{status: string, query: string} $filter
	 * @return array{0: array, 1: bool}
	 */
	private function readRows(array $filter, int $page): array
	{
		$rows = [];
		$hasNextPage = false;
		if ($page === 1 && $filter['status'] !== self::STATUS_GRANTED)
		{
			foreach ($this->readRequests($filter['query']) as $request)
			{
				$rows[] = ['kind' => self::STATUS_REQUEST] + $request;
			}
		}

		if ($filter['status'] !== self::STATUS_REQUEST)
		{
			[$grants, $hasNextPage] = $this->readGrantsPage($filter['query'], $page);
			foreach ($grants as $grant)
			{
				$rows[] = ['kind' => self::STATUS_GRANTED] + $grant;
			}
		}

		return [$rows, $hasNextPage];
	}

	private function readRequests(string $query): array
	{
		$result = $this->getProvider()->getRequests($this->officeId, $this->userId, $query);

		return $result->isSuccess() ? $result->getData()['items'] : [];
	}

	/**
	 * @return array{0: array, 1: bool}
	 */
	private function readGrantsPage(string $query, int $page): array
	{
		$previousCursor = $page > 1 ? $this->recallGrantsCursor($query, $page - 1) : null;
		$result = $previousCursor === null && $page > 1
			? $this->getProvider()->getGrantsPageByNumber($this->officeId, $this->userId, $query, $page)
			: $this->getProvider()->getGrantsPage($this->officeId, $this->userId, $query, $previousCursor)
		;
		if (!$result->isSuccess())
		{
			return [[], false];
		}

		$data = $result->getData();
		$this->rememberGrantsCursor($query, $page, $data['cursor']);

		return [$data['items'], $data['cursor'] !== null && $page < self::MAX_PAGE];
	}

	private function rememberGrantsCursor(string $query, int $page, ?array $cursor): void
	{
		$session = Application::getInstance()->getSession();
		$listKey = $this->getGrantsListKey($query);
		$lists = array_filter((array)$session->get(self::CURSORS_SESSION_KEY), 'is_array');
		$cursors = $lists[$listKey] ?? [];

		$cursors = array_filter(
			$cursors,
			static fn(int $storedPage): bool => $storedPage < $page,
			ARRAY_FILTER_USE_KEY,
		);
		if ($cursor !== null)
		{
			$cursors[$page] = $cursor;
		}

		unset($lists[$listKey]);
		$lists[$listKey] = $cursors;

		$session->set(self::CURSORS_SESSION_KEY, array_slice($lists, -self::CURSOR_LISTS_LIMIT, null, true));
	}

	/**
	 * @return array{decidedAt: int, id: int}|null
	 */
	private function recallGrantsCursor(string $query, int $page): ?array
	{
		$stored = Application::getInstance()->getSession()->get(self::CURSORS_SESSION_KEY);
		$cursors = is_array($stored) ? ($stored[$this->getGrantsListKey($query)] ?? null) : null;

		$cursor = is_array($cursors) ? ($cursors[$page] ?? null) : null;
		if (!is_array($cursor) || !isset($cursor['decidedAt'], $cursor['id']))
		{
			return null;
		}

		return ['decidedAt' => (int)$cursor['decidedAt'], 'id' => (int)$cursor['id']];
	}

	private function getGrantsListKey(string $query): string
	{
		return $this->userId . ':' . $this->officeId . ':' . md5($query);
	}

	/**
	 * @return array{status: string, query: string}
	 */
	private function readFilter(): array
	{
		$options = new FilterOptions(self::FILTER_ID, $this->getFilterPresets());
		$values = $options->getFilter($this->getFilterFields());

		$status = (string)($values['STATUS'] ?? '');
		if (!in_array($status, [self::STATUS_REQUEST, self::STATUS_GRANTED], true))
		{
			$status = '';
		}

		return [
			'status' => $status,
			'query' => trim((string)($values['FIND'] ?? '')),
		];
	}

	private function getFilterFields(): array
	{
		return [
			[
				'id' => 'STATUS',
				'name' => Loc::getMessage('STAFFTRACK_OFFICE_ACCESS_FILTER_STATUS'),
				'type' => 'list',
				'default' => true,
				'items' => [
					self::STATUS_REQUEST => Loc::getMessage('STAFFTRACK_OFFICE_ACCESS_FILTER_STATUS_REQUEST'),
					self::STATUS_GRANTED => Loc::getMessage('STAFFTRACK_OFFICE_ACCESS_FILTER_STATUS_GRANTED'),
				],
			],
		];
	}

	private function getFilterPresets(): array
	{
		return [
			self::PRESET_ATTENTION => [
				'name' => Loc::getMessage('STAFFTRACK_OFFICE_ACCESS_FILTER_PRESET_ATTENTION'),
				'fields' => ['STATUS' => self::STATUS_REQUEST],
			],
		];
	}

	/**
	 * @return list<array{id: int, title: string, url: string}>
	 */
	private function getOffices(): array
	{
		$managed = $this->getProvider()->getManagedOffices($this->userId);
		$this->excludedOfficeIds = $managed['excludedIds'];

		return array_map(
			fn(array $office): array => $office + ['url' => $this->getDrawerUrl($office['id'])],
			$managed['offices'],
		);
	}

	private function getDrawerUrl(int $officeId): string
	{
		$request = Context::getCurrent()->getRequest();
		$params = [self::OFFICE_ID_PARAM => $officeId];
		foreach (['IFRAME', 'IFRAME_TYPE'] as $name)
		{
			$value = $request->get($name);
			if (is_string($value) && $value !== '')
			{
				$params[$name] = $value;
			}
		}

		return (new Uri((string)$request->getRequestedPage()))->addParams($params)->getUri();
	}

	/**
	 * @param \Bitrix\Main\Error[] $errors
	 */
	private function readErrorKind(array $errors): string
	{
		foreach ($errors as $error)
		{
			if ($error->getCode() === OfficeErrorCode::NOT_FOUND)
			{
				return 'notFound';
			}
		}

		return 'denied';
	}

	protected function getAvailabilityProvider(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	private function showError(string $kind): void
	{
		$this->arResult = [
			'OFFICE_ID' => $this->officeId,
			'ERROR' => $kind,
		];
		$this->includeComponentTemplate('error');
	}

	private function isGridReload(): bool
	{
		$request = Context::getCurrent()->getRequest();

		return $request instanceof HttpRequest && (string)$request->getHeader('X-Ajax-Grid-UID') !== '';
	}

	protected function readProfilePath(): string
	{
		return (string)Option::get('intranet', 'path_user', '/company/personal/user/#USER_ID#/', SITE_ID);
	}

	protected function createFeed(): Feed
	{
		return new Feed(self::PAGE_PARAM, OfficeAccessProvider::GRANTS_PAGE_LIMIT);
	}

	protected function getProvider(): OfficeAccessProvider
	{
		$this->provider ??= new OfficeAccessProvider();

		return $this->provider;
	}
}
