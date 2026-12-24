<?php
namespace Bitrix\MessageService\Update;

use Bitrix\Main\Config\Option as MainOption;
use Bitrix\Main\Type\Callback;
use Bitrix\MessageService\Providers\CallbackAuth\Reregistration;

final class Agent
{
	public const INTERVAL = 600;
	public const MAX_ATTEMPTS = 5;
	public const ATTEMPT_OPTION = 'callback_reregister_attempt';

	private const MODULE_ID = 'messageservice';

	/**
	 * Re-registers the provider-side callback URLs and keeps its own name while the attempt budget
	 * lasts, so the agent survives a failure and is removed only after a success.
	 */
	public static function resetCallbackAgent(): string|Callback
	{
		$attempt = (int)MainOption::get(self::MODULE_ID, self::ATTEMPT_OPTION, '0');
		if ($attempt >= self::MAX_ATTEMPTS)
		{
			return '';
		}

		$outcomes = (new Reregistration())->run($attempt + 1);
		if (in_array(Reregistration::OUTCOME_ERROR, $outcomes, true))
		{
			MainOption::set(self::MODULE_ID, self::ATTEMPT_OPTION, (string)($attempt + 1));

			return new Callback([self::class, 'resetCallbackAgent']);
		}

		MainOption::delete(self::MODULE_ID, ['name' => self::ATTEMPT_OPTION]);

		return '';
	}
}
