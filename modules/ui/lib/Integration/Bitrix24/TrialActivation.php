<?php

declare(strict_types=1);

namespace Bitrix\UI\Integration\Bitrix24;

use Bitrix\Bitrix24\License\DemoLicense;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class TrialActivation
{
	public function isAvailable(): bool
	{
		return Loader::includeModule('bitrix24')
			&& method_exists(DemoLicense::class, 'activateVibePlusTrial');
	}

	public function activate(): Result
	{
		if ($this->isAvailable())
		{
			try
			{
				$result = $this->activateSharedTrial();
				if ($result->isSuccess())
				{
					return new Result();
				}

				$error = $result->getErrorCollection()->getErrorByCode('VIBE_DEMO_ACTIVATION_PENDING');
				if ($error !== null)
				{
					return (new Result())->addError($error);
				}
			}
			catch (\Throwable)
			{
			}
		}

		return (new Result())->addError(new Error(
			Loc::getMessage('UI_TRIAL_ACTIVATION_FAILED'),
			'UNKNOWN_ERROR',
		));
	}

	protected function activateSharedTrial(): Result
	{
		return DemoLicense::getCurrent()->activateVibePlusTrial();
	}
}
