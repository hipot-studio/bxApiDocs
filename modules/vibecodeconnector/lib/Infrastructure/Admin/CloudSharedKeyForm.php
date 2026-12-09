<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Admin;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Exception\InvalidEndpointUrlException;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\CloudEndpointProvider;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\EndpointUrlGuard;
use Bitrix\Vibecodeconnector\Internal\Service\PublicKey\CloudKeySourceSettings;
use Bitrix\Vibecodeconnector\Internal\Service\PublicKey\CloudSharedKeyProvisioner;
use Bitrix\Vibecodeconnector\Internal\Service\PublicKey\CloudSharedKeyStore;
use Bitrix\Vibecodeconnector\Internal\Service\PublicKey\PublicKeySource;

final class CloudSharedKeyForm
{
	public function __construct(
		private readonly CloudEndpointProvider $endpointProvider = new CloudEndpointProvider(),
		private readonly EndpointUrlGuard $endpointUrlGuard = new EndpointUrlGuard(),
		private readonly CloudKeySourceSettings $sourceSettings = new CloudKeySourceSettings(),
		private readonly CloudSharedKeyProvisioner $keyProvisioner = new CloudSharedKeyProvisioner(),
		private readonly CloudSharedKeyStore $keyStore = new CloudSharedKeyStore(),
	) {
	}

	public function refresh(): Result
	{
		$result = new Result();

		try
		{
			$this->keyProvisioner->provisionManually($this->keyStore->get());
		}
		catch (\Throwable $e)
		{
			$result->addError(new Error($e->getMessage()));
		}

		return $result;
	}

	public function saveAndRefresh(string $endpointUrl, string $source): Result
	{
		$endpointUrl = trim($endpointUrl);
		$result = new Result();

		try
		{
			if ($endpointUrl === '')
			{
				$this->endpointProvider->clearCloudUrl();
			}
			else
			{
				$this->endpointUrlGuard->assertValid($endpointUrl);
				$this->endpointProvider->setCloudUrl($endpointUrl);
			}
		}
		catch (InvalidEndpointUrlException $e)
		{
			$result->addError(new Error($e->getMessage()));

			return $result;
		}

		$this->sourceSettings->setSource(PublicKeySource::tryFromOrDefault($source));

		return $this->refresh();
	}
}
