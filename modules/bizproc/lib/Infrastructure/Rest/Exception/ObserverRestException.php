<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class ObserverRestException extends RestException implements SkipWriteToLogException
{
	private const PHRASE_PREFIX = 'BIZPROC_REST_OBSERVER_';

	private function __construct(
		private readonly string $registryCode,
		private readonly ?string $apiMessage,
		string $status,
	) {
		// The fields are set before the parent constructor: it reads the message right away.
		parent::__construct(status: $status);
	}

	public static function featureDisabled(): self
	{
		return new self('FEATURE_DISABLED', null, \CRestServer::STATUS_FORBIDDEN);
	}

	public static function invalidWorkflowId(): self
	{
		return new self('INVALID_WORKFLOW_ID', null, \CRestServer::STATUS_WRONG_REQUEST);
	}

	public static function invalidUserIds(): self
	{
		return new self('INVALID_USER_IDS', null, \CRestServer::STATUS_WRONG_REQUEST);
	}

	public static function workflowNotFound(): self
	{
		return new self('WORKFLOW_NOT_FOUND', null, \CRestServer::STATUS_WRONG_REQUEST);
	}

	/**
	 * An error of the observer API goes out with its own code and text, not with a phrase of this module.
	 */
	public static function fromApiError(string $code, string $message): self
	{
		return new self($code, $message, \CRestServer::STATUS_WRONG_REQUEST);
	}

	public function getRegistryCode(): string
	{
		return $this->registryCode;
	}

	protected function getLocalMessage(string $languageCode): string
	{
		return $this->apiMessage ?? parent::getLocalMessage($languageCode);
	}

	protected function getMessagePhraseCode(): string
	{
		return self::PHRASE_PREFIX . $this->registryCode;
	}
}
