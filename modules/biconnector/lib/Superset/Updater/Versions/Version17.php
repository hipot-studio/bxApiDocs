<?php

namespace Bitrix\BIConnector\Superset\Updater\Versions;

use Bitrix\BIConnector\Access\Rls\RlsFingerprint;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Creates the secret of the row conditions on the portals whose Superset was initialized before the secret existed.
 *
 * A valid secret is kept: a new one changes every fingerprint.
 */
final class Version17 extends BaseVersion
{
	public function run(): Result
	{
		$result = new Result();
		if (!(new RlsFingerprint())->ensureSecret())
		{
			$result->addError(new Error('Cannot create the secret of the row conditions'));
		}

		return $result;
	}
}
