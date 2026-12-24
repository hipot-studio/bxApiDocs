<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

use Bitrix\Main\HttpRequest;
use Bitrix\MessageService\DTO;
use Bitrix\MessageService\Providers\CallbackAuth\DeniedException;
use Bitrix\MessageService\Providers\CallbackAuth\Guard;

/**
 * Base of every callback handler: respond() authenticates the request before the subclass sees
 * it, so a refused request answers 403 with an empty body without running any branch.
 */
abstract class Base
{
	protected string $senderId;
	protected array $query;
	protected array $post;
	protected int $attempt;
	protected ?string $body;

	private ?Guard $guard = null;

	public function __construct(
		string $senderId,
		array $query = [],
		array $post = [],
		int $attempt = 1,
		?string $body = null
	)
	{
		$this->senderId = $senderId;
		$this->query = $query;
		$this->post = $post;
		$this->attempt = $attempt;
		$this->body = $body;
	}

	final public function respond(): DTO\Response
	{
		try
		{
			$this->guard()->authorize();

			return $this->handle();
		}
		catch (DeniedException $exception)
		{
			return new DTO\Response([
				'statusCode' => 403,
				'body' => '',
			]);
		}
	}

	abstract protected function handle(): DTO\Response;

	/**
	 * The handler receives an already authenticated request and never calls authorize() itself.
	 */
	protected function isLegacyMode(): bool
	{
		return $this->guard()->isLegacyMode();
	}

	protected function allowsLegacyWindow(): bool
	{
		return true;
	}

	protected function readBody(): string
	{
		if ($this->body !== null)
		{
			return $this->body;
		}

		return (string)HttpRequest::getInput();
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function decodeBody(): array
	{
		$text = $this->readBody();
		if ($text === '')
		{
			return [];
		}

		try
		{
			$decoded = \Bitrix\Main\Web\Json::decode($text);
		}
		catch (\Throwable $exception)
		{
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}

	protected function guard(): Guard
	{
		$this->guard ??= new Guard(
			$this->senderId,
			$this->providedToken(),
			$this->attempt,
			$this->allowsLegacyWindow(),
			$this->hasMalformedToken()
		);

		return $this->guard;
	}

	protected function ok(): DTO\Response
	{
		return new DTO\Response([
			'statusCode' => 200,
			'body' => '',
		]);
	}

	private function providedToken(): ?string
	{
		$token = $this->query['token'] ?? null;

		return is_string($token) ? $token : null;
	}

	/**
	 * Tells a request that carries no token from one that carries something that is not a token.
	 */
	private function hasMalformedToken(): bool
	{
		return array_key_exists('token', $this->query) && !is_string($this->query['token']);
	}
}
