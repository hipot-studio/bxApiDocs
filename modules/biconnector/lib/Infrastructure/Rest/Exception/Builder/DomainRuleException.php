<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Support\DomainRuleMessageCatalog;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;

class DomainRuleException extends BuilderRestException
{
	protected const STATUS = \CRestServer::STATUS_WRONG_REQUEST;

	public function __construct(
		array $data = [],
		?\Throwable $previous = null,
		private readonly ?string $operationMessage = null,
	)
	{
		parent::__construct($data, $previous);
	}

	public function getFailureCode(): FailureCode
	{
		return FailureCode::DomainRule;
	}

	protected function getMessagePhraseCode(): string
	{
		return ($this->operationMessage === null ? null : DomainRuleMessageCatalog::phraseCode($this->operationMessage))
			?? 'BICONNECTOR_REST_BUILDER_EXCEPTION_DOMAIN_RULE'
		;
	}
}
