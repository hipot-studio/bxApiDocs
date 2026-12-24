<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception;

use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionError;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class DataConnectionRefusal extends RestException implements SkipWriteToLogException
{
	public function __construct(
		private readonly string $refusalCode,
		private readonly ?UserFacingError $safeError = null,
		private readonly ?RestException $fallback = null,
		private readonly ?int $retryAfter = null,
		private ?string $correlationId = null,
		?string $status = null,
	)
	{
		parent::__construct(status: $status);
	}

	private ?array $createdDatasetIds = null;

	/**
	 * Reports the datasets created by the call before it was refused, so the agent does not create them again.
	 */
	public function withCreatedDatasetIds(array $datasetIds, ?string $correlationId): self
	{
		$this->createdDatasetIds = $datasetIds;
		$this->correlationId ??= $correlationId;

		return $this;
	}

	public function getRegistryCode(): string
	{
		return $this->refusalCode;
	}

	public function output(?string $responseLanguage = null): array
	{
		$output = parent::output($responseLanguage);
		if ($this->retryAfter !== null)
		{
			$output['data'] = ['retryAfter' => $this->retryAfter];
		}

		if ($this->createdDatasetIds !== null)
		{
			$output['data']['createdDatasetIds'] = $this->createdDatasetIds;
		}

		if ($this->correlationId !== null)
		{
			$output['data']['correlationId'] = $this->correlationId;
		}

		return $output;
	}

	protected function getLocalMessage(string $languageCode): string
	{
		if ($this->safeError !== null)
		{
			return $this->safeError->getLocalizableMessage()?->localize($languageCode)
				?? $this->safeError->getMessage();
		}
		if ($this->fallback !== null)
		{
			return $this->fallback->output($languageCode)['message'];
		}

		return parent::getLocalMessage($languageCode);
	}

	protected function getMessagePhraseCode(): string
	{
		return $this->refusalCode === DataConnectionError::ERROR_UNAVAILABLE
			? 'BICONNECTOR_DATA_CONNECTION_REST_UNAVAILABLE' : 'BICONNECTOR_DATA_CONNECTION_REST_BUSY';
	}
}
