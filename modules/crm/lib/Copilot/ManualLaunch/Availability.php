<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

Loc::loadMessages(__FILE__);

final class Availability
{
	public const PERMISSIONS_REQUIRED = 'CRM_AI_PERMISSIONS_REQUIRED';
	public const DISABLED = 'CRM_AI_DISABLED';
	public const SCENARIO_DISABLED = 'CRM_AI_SCENARIO_DISABLED';
	public const READ_DENIED = 'CRM_AI_READ_DENIED';
	public const EDIT_DENIED = 'CRM_AI_EDIT_DENIED';
	public const UNSUPPORTED = 'CRM_AI_UNSUPPORTED';
	public const RESULT_CHANGED = 'CRM_AI_RESULT_CHANGED';

	public static function result(string $scenario, array $codes = [], array $missingPermissions = []): Result
	{
		Loader::requireModule('ui');

		$codes = array_values(array_unique($codes));
		$names = implode(', ', array_column($missingPermissions, 'name'));
		$reasons = [];
		foreach ($codes as $code)
		{
			$messageCode = $code === self::PERMISSIONS_REQUIRED ? 'CRM_AI_MISSING_PERMISSIONS' : $code;
			$message = Loc::getMessage($messageCode, [
				'#PERMISSIONS#' => $names,
				'#COPILOT_NAME#' => (new CopilotNameService())->getCopilotName(),
			]) ?? $code;
			if ($code === self::PERMISSIONS_REQUIRED && !str_contains($message, $names))
			{
				$message .= ': ' . $names;
			}
			$reasons[] = ['code' => $code, 'message' => $message];
		}
		$customData = [
			'version' => 1,
			'scenario' => $scenario,
			'missingPermissions' => $missingPermissions,
			'reasons' => $reasons,
		];
		$result = new Result();
		$result->setData([
			'version' => 1,
			'scenarios' => [
				$scenario => [
					'allowed' => $codes === [],
					'reasons' => $reasons,
					'missingPermissions' => $missingPermissions,
				],
			],
		]);
		foreach ($reasons as $reason)
		{
			$result->addError(new Error($reason['message'], $reason['code'], $customData));
		}

		return $result;
	}
}
