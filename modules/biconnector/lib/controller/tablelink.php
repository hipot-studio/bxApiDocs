<?php

namespace Bitrix\BIConnector\Controller;

use Bitrix\BIConnector\Access\Service\TableLinkAccess;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkError;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkErrorPresenter;
use Bitrix\BIConnector\Public\Provider\TableLink\TableLinkEditorProvider;
use Bitrix\BIConnector\Superset\ActionFilter\BIConstructorAccess;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;

/**
 * Reading of the links between table rows for the window of a link: `biconnector.TableLink.*`.
 *
 * The links are changed by the save of a table group and of the rights slider, not here.
 */
class TableLink extends Controller
{
	public const MAX_TABLE_CODES = 1000;

	protected function getDefaultPreFilters(): array
	{
		$additionalFilters = [
			new BIConstructorAccess(),
		];

		if (Loader::includeModule('intranet'))
		{
			$additionalFilters[] = new IntranetUser();
		}

		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			...$additionalFilters,
		];
	}

	/**
	 * @param string[] $tableCodes Empty by default: a form has no value for an empty list.
	 *
	 * @return array{links: object, tables: object}|null
	 */
	public function getLinksAction(array $tableCodes = []): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}

		if (count($tableCodes) > self::MAX_TABLE_CODES)
		{
			$this->addError($this->createPresenter()->present(
				TableLinkError::create(TableLinkError::TOO_MANY_TABLES, ['limit' => self::MAX_TABLE_CODES]),
			));

			return null;
		}

		$answer = $this->createProvider()->getLinks($tableCodes);
		// Objects by the code of the table even when empty: an empty array would reach the client as a list.
		$answer['links'] = (object)$answer['links'];
		$answer['tables'] = (object)$answer['tables'];

		return $answer;
	}

	/**
	 * The roles that lose the restriction when the saved link of the table is removed or changed, by the saved
	 * rights: the window of the confirmation shows them before the save.
	 *
	 * @return array|null Null - the table has no link, or the request is refused.
	 */
	public function getWidenRolesAction(string $tableCode): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}

		return $this->createProvider()->getWidenRoles($tableCode);
	}

	protected function createProvider(): TableLinkEditorProvider
	{
		return new TableLinkEditorProvider();
	}

	private function checkAccess(): bool
	{
		$code = null;
		if (!Feature::isTableLinksEnabled())
		{
			$code = TableLinkError::FEATURE_DISABLED;
		}
		elseif (!(new TableLinkAccess())->canRead((int)CurrentUser::get()->getId()))
		{
			$code = TableLinkError::ACCESS_DENIED;
		}

		if ($code === null)
		{
			return true;
		}

		$this->addError($this->createPresenter()->present(TableLinkError::create($code)));

		return false;
	}

	private function createPresenter(): TableLinkErrorPresenter
	{
		return new TableLinkErrorPresenter();
	}
}
