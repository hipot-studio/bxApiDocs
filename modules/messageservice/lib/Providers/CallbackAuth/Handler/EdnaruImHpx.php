<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

use Bitrix\MessageService\DTO;
use Bitrix\MessageService\Sender\Sms\EdnaruImHpx as EdnaruImHpxSender;

/**
 * The module callback of ednaruimhpx owns no registration URL: the address is inserted into the
 * provider cabinet once, so the request is authenticated unconditionally, without a legacy window.
 */
final class EdnaruImHpx extends Base
{
	/** @var callable|null */
	private $provider;

	public function __construct(
		string $senderId,
		array $query = [],
		array $post = [],
		int $attempt = 1,
		?string $body = null,
		?callable $provider = null
	)
	{
		parent::__construct($senderId, $query, $post, $attempt, $body);

		$this->provider = $provider;
	}

	protected function allowsLegacyWindow(): bool
	{
		return false;
	}

	protected function handle(): DTO\Response
	{
		$provider = $this->provider !== null ? ($this->provider)() : new EdnaruImHpxSender();

		if (!is_object($provider) || !method_exists($provider, 'processIncomingRequest'))
		{
			return new DTO\Response([
				'statusCode' => 400,
				'body' => 'Parse error',
			]);
		}

		return $provider->processIncomingRequest($this->readBody());
	}
}
