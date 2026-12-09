<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Document\OnlyOffice\OnlyOfficeHandler;
use Bitrix\Disk\Document\Vibeoffice\Logging\SafeEventLog;
use Bitrix\Disk\Public\Command\ChangeDefaultViewerServiceCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

class CloudDocumentsChoice
{
	private const NOT_SELECTED = 'DISK_VIBEOFFICE_VIEWER_NOT_SELECTED';

	public function select(): Result
	{
		$first = $this->changeViewer();
		if ($first->isSuccess())
		{
			return $first;
		}

		$second = $this->changeViewer();
		if ($second->isSuccess())
		{
			return $second;
		}

		// Command errors can contain database diagnostics. Only their codes are safe to publish.
		$codes = array_map(
			static fn (Error $error): string => (string)$error->getCode(),
			array_merge($first->getErrors(), $second->getErrors()),
		);
		try
		{
			SafeEventLog::write('WARNING', self::NOT_SELECTED, Json::encode(['attempts' => 2, 'codes' => $codes]));
		}
		catch (\Throwable)
		{
			// A logging failure must not prevent the controller from saving the registration.
		}

		return (new Result())->addError(new Error(self::notSelectedMessage(), 'should_show_in_ui'));
	}

	public static function notSelectedMessage(): string
	{
		return (string)Loc::getMessage(self::NOT_SELECTED);
	}

	protected function changeViewer(): Result
	{
		return (new ChangeDefaultViewerServiceCommand(code: OnlyOfficeHandler::getCode()))->run();
	}
}
