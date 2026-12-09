<?php

namespace Bitrix\Bizproc\Controller;

use Bitrix\Main;
use Bitrix\Main\Engine\JsonPayload;

class WebhookCallback extends Base
{
	private const TOKEN_SALT = 'bizproc.webhook.callback';

	public const RESPONSE_BODY_LENGTH_MAX = 1048576;

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();
		$configureActions['response'] = [
			'-prefilters' => [
				Main\Engine\ActionFilter\Csrf::class,
				Main\Engine\ActionFilter\Authentication::class,
			],
			'+prefilters' => [
				new Main\Engine\ActionFilter\CloseSession(),
			],
		];

		return $configureActions;
	}

	public function responseAction(string $token, JsonPayload $payload): void
	{
		$extracted = static::extractToken($token);

		if ($extracted === null)
		{
			return;
		}

		[$workflowId, $activityName, $eventId] = $extracted;
		$data = $payload->getData();

		$this->sendExternalEvent($workflowId, $activityName, [
			'EVENT_ID' => $eventId,
			'RESPONSE' => [
				'ok' => ($data['ok'] ?? null) === true,
				'answer' => static::truncateResponseBody(\CBPHelper::stringify($data['answer'] ?? null)),
				'error' => \CBPHelper::stringify($data['error'] ?? null),
			],
		]);
	}

	public static function truncateResponseBody(string $body): string
	{
		return strlen($body) > self::RESPONSE_BODY_LENGTH_MAX
			? mb_strcut($body, 0, self::RESPONSE_BODY_LENGTH_MAX)
			: $body
		;
	}

	protected function sendExternalEvent(string $workflowId, string $activityName, array $parameters): void
	{
		$errors = [];
		\CBPDocument::SendExternalEvent($workflowId, $activityName, $parameters, $errors);
	}

	public static function getCallbackUrl(
		string $workflowId,
		string $activityName,
		string $eventId,
		?Main\Engine\UrlManager $urlManager = null
	): string
	{
		$urlManager ??= Main\Engine\UrlManager::getInstance();

		return $urlManager->create(
			'bizproc.webhookcallback.response',
			[
				'token' => static::generateToken($workflowId, $activityName, $eventId),
			],
			true
		)->getUri();
	}

	public static function generateToken(string $workflowId, string $activityName, string $eventId): string
	{
		$signer = new Main\Security\Sign\Signer();

		return $signer->sign(
			implode('|', [$workflowId, $activityName, $eventId]),
			self::TOKEN_SALT
		);
	}

	/**
	 * @return array{string, string, string}|null
	 */
	public static function extractToken(string $token): ?array
	{
		$signer = new Main\Security\Sign\Signer();

		try
		{
			$unsigned = $signer->unsign($token, self::TOKEN_SALT);
		}
		catch (\Exception)
		{
			return null;
		}

		$parts = explode('|', $unsigned);

		return count($parts) === 3 ? $parts : null;
	}
}
