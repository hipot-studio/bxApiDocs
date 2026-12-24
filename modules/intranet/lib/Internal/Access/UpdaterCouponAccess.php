<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Access;

use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Loader;
use Bitrix\Security\IPRuleExclMaskTable;
use CSecurityIPRule;

class UpdaterCouponAccess
{
	public function canActivate(): bool
	{
		if (!CurrentUser::get()->canDoOperation('install_updates'))
		{
			return false;
		}

		if (
			!Loader::includeModule('security')
			|| !CSecurityIPRule::IsActive()
			|| CSecurityIPRule::CheckAntiFile()
		)
		{
			return true;
		}

		$request = Context::getCurrent()->getRequest();
		$address = $request instanceof HttpRequest ? (string)$request->getRemoteAddress() : '';

		if (ip2long($address) === false)
		{
			return false;
		}

		$updaterPath = '/bitrix/admin/update_system_act.php';
		$filter = ['=ACTIVE' => 'Y', '=ADMIN_SECTION' => 'Y', 'IP' => $address];
		$matchPathInQuery = CACHED_b_sec_iprule === false;

		if ($matchPathInQuery)
		{
			$filter['PATH'] = $updaterPath;
		}

		$rules = CSecurityIPRule::GetList(['ID', 'ACTIVE_FROM_TIMESTAMP', 'ACTIVE_TO_TIMESTAMP'], $filter, []);
		$now = time();

		while ($rule = $rules->Fetch())
		{
			$activeFrom = (int)$rule['ACTIVE_FROM_TIMESTAMP'];
			$activeTo = (int)$rule['ACTIVE_TO_TIMESTAMP'];

			if ($activeFrom > $now || ($activeTo > 0 && $activeTo < $now))
			{
				continue;
			}

			$ruleId = (int)$rule['ID'];

			if (
				$matchPathInQuery
				|| (CSecurityIPRule::GetRuleInclMasks($ruleId) !== [] && !$this->isPathExcluded($ruleId, $updaterPath))
			)
			{
				return false;
			}
		}

		return true;
	}

	private function isPathExcluded(int $ruleId, string $path): bool
	{
		$masks = IPRuleExclMaskTable::getList([
			'select' => ['PREG_MASK'],
			'filter' => ['=IPRULE_ID' => $ruleId],
		]);

		while ($mask = $masks->fetch())
		{
			if (preg_match('#^' . $mask['PREG_MASK'] . '$#', $path) === 1)
			{
				return true;
			}
		}

		return false;
	}
}
