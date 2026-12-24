<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\ImBot;

use Bitrix\ImBot\Bot\Support24;
use CIMMessenger;

class SupportService
{
	public const MESSAGE_PARAM_AI_SOURCE = 'IMOL_AI_SOURCE';
	public const AI_SOURCE_VALUE = 'BitrixGPT';

	public function __construct()
	{
	}

	public function createDialog(int $userId): int
	{
		return Support24::addSupportQuestion($userId);
	}

	public function sendQuestion(int $userId, int $chatId, string $message, array $params = [])
	{
		$fields = [
			'MESSAGE' => $message,
			'MESSAGE_TYPE' => 'C',
			'FROM_USER_ID' => $userId,
			'DIALOG_ID' => 'chat' . $chatId,
			'SKIP_USER_CHECK' => 'Y',
			'WAIT_FULL_EXECUTION' => 'N',
		];

		if ($params !== [])
		{
			$fields['PARAMS'] = $params;
		}

		CIMMessenger::Add($fields);
	}
}