<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\Dto\NodeInputFileTokenPayload;
use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\Web\Json;
use InvalidArgumentException;

final class NodeInputFileTokenService
{
	private const TOKEN_SALT = 'aiassistant.node.input.file';

	public function __construct(private readonly TimeSigner $signer = new TimeSigner())
	{
	}

	public function issue(NodeInputFileTokenPayload $payload, int $expiresAt): string
	{
		return $this->signer->sign(Json::encode($payload->toArray()), $expiresAt, self::TOKEN_SALT);
	}

	public function verify(string $token): NodeInputFileTokenPayload
	{
		$payload = Json::decode($this->signer->unsign($token, self::TOKEN_SALT));
		if (!is_array($payload))
		{
			throw new InvalidArgumentException('Invalid input file token payload.');
		}

		return NodeInputFileTokenPayload::fromArray($payload);
	}
}
