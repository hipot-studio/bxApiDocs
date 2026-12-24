<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\Main\Context;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\Web\Json;
use InvalidArgumentException;
use Throwable;

final class AiNodeFileUploadToken extends Base
{
	private const TOKEN_SALT = 'aiassistant.node.output.file';
	private const ERROR_CODE = 'FILE_OUTPUT_UNAUTHORIZED';

	public function __construct(private readonly TimeSigner $signer = new TimeSigner())
	{
		parent::__construct();
	}

	public function issue(string $runId, int $actorId, string $nonce, int $deadlineAt): string
	{
		if ($runId === '' || $actorId <= 0 || strlen($nonce) !== 32 || $deadlineAt <= 0)
		{
			throw new InvalidArgumentException('Invalid file output permission.');
		}

		return $this->signer->sign(Json::encode([
			'runId' => $runId,
			'actorId' => $actorId,
			'nonce' => $nonce,
			'deadlineAt' => $deadlineAt,
		]), $deadlineAt, self::TOKEN_SALT);
	}

	public function verify(string $token): array
	{
		$payload = Json::decode($this->signer->unsign($token, self::TOKEN_SALT));
		if (
			!is_array($payload)
			|| !is_string($payload['runId'] ?? null)
			|| !is_int($payload['actorId'] ?? null)
			|| !is_string($payload['nonce'] ?? null)
			|| strlen($payload['nonce']) !== 32
			|| !is_int($payload['deadlineAt'] ?? null)
		)
		{
			throw new InvalidArgumentException('Invalid file output token payload.');
		}

		return [
			'runId' => $payload['runId'],
			'actorId' => $payload['actorId'],
			'nonce' => $payload['nonce'],
			'deadlineAt' => $payload['deadlineAt'],
		];
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		try
		{
			$authorization = $this->verify($this->extractBearerToken());
		}
		catch (Throwable)
		{
			Context::getCurrent()?->getResponse()->setStatus(401);
			$this->addError(new Error('Unauthorized.', self::ERROR_CODE));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		$action = $this->getAction();
		$action->setArguments(['fileOutputAuthorization' => $authorization]);

		return null;
	}

	private function extractBearerToken(): string
	{
		$context = Context::getCurrent();
		$header = $context?->getRequest()->getHeader('Authorization');
		if ($header === null || $header === '')
		{
			$header = $context?->getServer()->get('REMOTE_USER');
		}
		if (!is_string($header) || preg_match('/^Bearer ([^\s]+)$/D', $header, $matches) !== 1)
		{
			throw new InvalidArgumentException('Invalid authorization header.');
		}

		return $matches[1];
	}
}
