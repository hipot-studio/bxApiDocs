<?php

declare(strict_types=1);

namespace Bitrix\Intranet\User\Grid\Panel\Action;

use Bitrix\Intranet\Internal\Integration\StaffTrack\EmployeeOfficeFilter;
use Bitrix\Intranet\User\Grid\Settings\UserSettings;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class AssignOfficeAction extends JsAction
{
	private const EXTENSION = 'stafftrack.employee-office-assign';

	public static function getId(): string
	{
		return 'assignOffice';
	}

	public static function isAvailable(UserSettings $settings): bool
	{
		return EmployeeOfficeFilter::isAvailable($settings->getCurrentUserId());
	}

	public function processRequest(HttpRequest $request, bool $isSelectedAllRows, ?Filter $filter): ?Result
	{
		return null;
	}

	public function getControl(): ?array
	{
		return $this->getButtonControl(Loc::getMessage('INTRANET_USER_LIST_GROUP_ACTION_ASSIGN_OFFICE_TITLE'));
	}

	protected function getJsCallBack(): string
	{
		$params = \CUtil::PhpToJSObject([
			'gridId' => $this->getSettings()->getID(),
			'buttonId' => self::getId(),
		]);

		return 'BX.Runtime.loadExtension("' . self::EXTENSION . '")'
			. '.then((exports) => exports.EmployeeOfficeAssign.run(' . $params . '))'
		;
	}
}
