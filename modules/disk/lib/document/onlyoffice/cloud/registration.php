<?php

namespace Bitrix\Disk\Document\OnlyOffice\Cloud;

use Bitrix\Disk\Document\OnlyOffice\Configuration;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

final class Registration extends BaseSender
{
	/** @var string */
	private $languageId = 'en';
	private bool $answeredByCloud = false;

	/**
	 * Whether the last request got a parsed answer of the document proxy: its failure is then a decision of the cloud,
	 * otherwise it is a transport failure (no connection, HTTP status, empty or broken body) that may pass.
	 */
	public function isLastAnswerFromCloud(): bool
	{
		return $this->answeredByCloud;
	}

	public function setLanguageId(string $languageId): self
	{
		if ($languageId)
		{
			$this->languageId = $languageId;
		}

		return $this;
	}

	public function unregisterPortal(): Result
	{
		$cloudRegistrationData = (new Configuration())->getStoredCloudRegistrationData();
		if (!$cloudRegistrationData)
		{
			$result = new Result();
			$result->addError(new Error('There is empty cloud registration data.'));

			return $result;
		}

		$data = [
			'clientId' => $cloudRegistrationData['clientId'],
			'languageId' => $this->languageId,
		];

		/** @see \Bitrix\DocumentProxy\Controller\Registration::unregisterClientAction */
		return $this->performRequest('documentproxy.Registration.unregisterClient', $data);
	}

	public function registerPortal(): Result
	{
		$hostUrl = UrlManager::getInstance()->getHostUrl();
		/** @see \Bitrix\DocumentProxy\Controller\Registration::registerClientAction */
		$data = [
			'domain' => $hostUrl,
			'languageId' => $this->languageId,
		];

		$this->tempSecretStored = null;
		try
		{
			return $this->performRequest('documentproxy.Registration.registerClient', $data);
		}
		finally
		{
			// The proxy verifies the domain several times inside this request, so the secret lives till its end.
			if ($this->tempSecretStored !== null)
			{
				$ownSecret = $this->tempSecretStored;
				$this->tempSecretStored = null;
				try
				{
					(new Configuration())->resetTempSecretForDomainVerificationIfSame($ownSecret);
				}
				catch (\Throwable)
				{
					// A failing option write must not replace the registration result.
				}
			}
		}
	}

	private ?string $tempSecretStored = null;

	protected function buildHttpClient(): HttpClient
	{
		$httpClient = new HttpClient($this->getHttpClientParameters());
		$httpClient->shouldFetchBody(function (Response $response)  {
			$tempSecret = $response->getHeadersCollection()->get('X-Temp-Secret');
			if ($tempSecret)
			{
				(new Configuration())->storeTempSecretForDomainVerification($tempSecret);
				$this->tempSecretStored = (string)$tempSecret;
			}

			return true;
		});

		return $httpClient;
	}

	protected function createAnswerForJsonResponse($queryResult, $response, $errors, $status): Result
	{
		$this->answeredByCloud = false;
		if ($queryResult && (int)$status === 200 && is_string($response) && $response !== '')
		{
			try
			{
				$this->answeredByCloud = is_array(Json::decode($response));
			}
			catch (ArgumentException)
			{
				// A body that is not JSON is not an answer of the cloud.
			}
		}

		return parent::createAnswerForJsonResponse($queryResult, $response, $errors, $status);
	}
}
