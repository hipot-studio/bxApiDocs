<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\UserConsent\Agreement;
use Bitrix\Main\UserConsent\Consent;
use Bitrix\Main\UserConsent\Internals\AgreementTable;
use Bitrix\Main\UserConsent\Internals\ConsentTable;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\AiAssistant\RemoteMcp;

/**
 * Repository for managing MCP connection consent records using core user agreements
 */
class ConnectionConsentRepository
{
	private const AGREEMENT_CODE = 'remote_mcp_connection';
	private const ORIGINATOR_ID = 'aiassistant';

	public function __construct(private readonly RemoteMcp\Agreement $remoteMcpAgreement)
	{
	}

	public function saveConsent(int $userId, int $mcpServerId): Result
	{
		$result = new Result();
		$agreementId = $this->getRemoteMcpConnectionAgreementId();

		if (!$agreementId)
		{
			$result->addError(new Error('Failed to create or get agreement'));

			return $result;
		}

		if ($this->isAcceptedByUser(agreementId: $agreementId, userId: $userId, mcpServerId: $mcpServerId))
		{
			return $result;
		}

		if (!$this->acceptByUser(agreementId: $agreementId, userId: $userId, mcpServerId: $mcpServerId))
		{
			$result->addError(new Error('Failed to save consent'));
		}

		return $result;
	}

	public function isAcceptedByUser(int $agreementId, int $userId, int $mcpServerId): bool
	{
		$res = ConsentTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $userId)
			->where('AGREEMENT_ID', $agreementId)
			->where('ORIGINATOR_ID', self::ORIGINATOR_ID)
			->where('ORIGIN_ID', $mcpServerId)
			->setLimit(1)
			->fetch()
		;

		return !empty($res);
	}

	public function acceptByUser(int $agreementId, int $userId, int $mcpServerId): bool
	{
		return Consent::addByContext(
			agreementId: $agreementId,
			originatorId: self::ORIGINATOR_ID,
			originId: $mcpServerId,
			params: ['USER_ID' => $userId]
		) !== null;
	}

	public function getRemoteMcpConnectionAgreementId(): ?int
	{
		$agreement = AgreementTable::query()
			->setSelect(['ID'])
			->where('CODE', self::AGREEMENT_CODE)
			->setLimit(1)
			->setCacheTtl(86400)
			->fetch()
		;

		if ($agreement)
		{
			return (int)$agreement['ID'];
		}

		$lang = Loader::includeModule('bitrix24')
			? \CBitrix24::getPortalZone()
			: Context::getCurrent()?->getLanguage()
		;

		$addResult = AgreementTable::add([
			'CODE' => self::AGREEMENT_CODE,
			'LANGUAGE_ID' => $lang,
			'TYPE' => Agreement::TYPE_CUSTOM,
			'NAME' => $this->remoteMcpAgreement->getTitle(),
			'AGREEMENT_TEXT' => $this->remoteMcpAgreement->getCompiledText(),
			'IS_AGREEMENT_TEXT_HTML' => 'Y'
		]);

		if (!$addResult->isSuccess())
		{
			return null;
		}

		return $addResult->getId();
	}
}
