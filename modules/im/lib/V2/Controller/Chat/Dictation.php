<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Controller\Chat;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Controller\BaseController;
use Bitrix\Im\V2\Integration\AI\Dictation\DictationManager;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;

class Dictation extends BaseController
{
	public function configureActions()
	{
		$config = parent::configureActions();

		// transcribe stores a record and queues an AI job, so GET - which the default prefilters
		// of the platform allow next to POST - has no business here
		$config['transcribe'] = [
			'+prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			],
		];

		return $config;
	}

	/**
	 * The answer names the queued job and comes back at once: the recognized text reaches the
	 * author of the record later, by a pull event of its own.
	 *
	 * @param array{content?: string} $fields the m4a record, its content in base64. The name of the
	 *        record is not taken from the client: the format is fixed and the name on the disk is
	 *        given by the server.
	 * @restMethod im.v2.Chat.Dictation.transcribe
	 */
	public function transcribeAction(
		Chat $chat,
		array $fields,
		DictationManager $dictationManager,
		CurrentUser $currentUser,
	): ?array
	{
		$result = $dictationManager->start(
			$chat,
			(int)$currentUser->getId(),
			(string)($fields['content'] ?? ''),
		);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getResult();
	}
}
