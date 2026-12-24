<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\MessageService\Sender\Sms\Ednaru;
use Bitrix\MessageService\Sender\Sms\SmsEdnaru;
use Bitrix\MessageService\Sender\Sms\SmsRu;
use Bitrix\MessageService\Sender\SmsManager;

/**
 * Re-registers the senders that store the callback URL on the provider side.
 *
 * The four streaming providers receive the new URL with the next send, so only Edna, SmsEdnaru and
 * SMS.RU are visited. A failure is logged neutrally and does not stop the remaining senders.
 */
final class Reregistration
{
	public const OUTCOME_OK = 'ok';
	public const OUTCOME_SKIPPED = 'skipped';
	public const OUTCOME_ERROR = 'error';

	private const STAGES = [
		Ednaru::ID => Log::STAGE_CALLBACK_SET,
		SmsEdnaru::ID => Log::STAGE_CALLBACK_SET,
		SmsRu::ID => Log::STAGE_CALLBACK_ADD,
	];

	/** @var callable */
	private $senderFactory;

	public function __construct(?callable $senderFactory = null)
	{
		$this->senderFactory = $senderFactory ?? static function (string $senderId): ?object {
			return SmsManager::getSenderById($senderId);
		};
	}

	/**
	 * @return array<string, string> per-target outcome
	 */
	public function run(int $attempt): array
	{
		$outcomes = [];
		foreach (self::STAGES as $senderId => $stage)
		{
			$sender = ($this->senderFactory)($senderId);
			if (
				!is_object($sender)
				|| !method_exists($sender, 'isRegistered')
				|| !method_exists($sender, 'resetCallback')
				|| !$sender->isRegistered()
			)
			{
				$outcomes[$senderId] = self::OUTCOME_SKIPPED;

				continue;
			}

			$outcome = self::OUTCOME_ERROR;
			try
			{
				$result = $sender->resetCallback();
				if (!is_object($result) || !method_exists($result, 'isSuccess') || $result->isSuccess())
				{
					$outcome = self::OUTCOME_OK;
				}
			}
			catch (\Throwable $exception)
			{
				$outcome = self::OUTCOME_ERROR;
			}

			if ($outcome === self::OUTCOME_ERROR)
			{
				(new Log())->registrationError($senderId, $stage, $attempt);
			}

			$outcomes[$senderId] = $outcome;
		}

		return $outcomes;
	}
}
