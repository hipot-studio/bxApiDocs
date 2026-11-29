<?php

namespace Bitrix\Sign\Service\Sign\Protocol;

use Bitrix\Sign\Service\Api\Document\ProtocolSignatureInfoService;
use Bitrix\Sign\Service\ApiService;

/**
 * Builds a client of the requisites endpoint bound by a timeout shorter than the usual one, for a request that
 * must not outlive the requisites deadline of the protocol.
 */
class SignatureInfoClientFactory
{
	public function __construct(
		private readonly string $apiEndpoint,
	)
	{
	}

	public function create(int $timeoutSeconds): ProtocolSignatureInfoService
	{
		$timeout = max($timeoutSeconds, 1);

		return new ProtocolSignatureInfoService(
			new ApiService(
				apiEndpoint: $this->apiEndpoint,
				timeout: $timeout,
				streamTimeout: $timeout,
			),
		);
	}
}
