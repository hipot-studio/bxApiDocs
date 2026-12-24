<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Guard;

use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;

class BitrixGptAgreementGuard implements Guard
{
	private const MODULE_AI_ID = 'ai';
	private const OPTION_AGREEMENT_STATUS = 'bitrixgpt_agreement_status';
	private const AGREEMENT_ACCEPTED = 'Y';
	private const AGREEMENT_DECLINED = 'N';

	private bool $hasAccess;

	public function hasAccess(?int $userId = null): bool
	{
		if (!isset($this->hasAccess))
		{
			$this->hasAccess = $this->isAvailableForExternalRequest();
		}

		return $this->hasAccess;
	}

	public function isAvailableForExternalRequest(): bool
	{
		$isBitrix24Included = $this->isBitrix24ModuleIncluded();

		if (
			!$this->isBelarusPortal()
			|| !$isBitrix24Included
			|| ($this->getAgreementStatus() === self::AGREEMENT_ACCEPTED)
		)
		{
			return true;
		}

		return false;
	}

	private function isBitrix24ModuleIncluded(): bool
	{
		try
		{
			return Loader::includeModule('bitrix24');
		}
		catch (LoaderException)
		{
			return false;
		}
	}

	private function getAgreementStatus(): ?string
	{
		$value = Option::get(self::MODULE_AI_ID, self::OPTION_AGREEMENT_STATUS);
		$hasAgreementStatus = in_array(
			$value,
			[self::AGREEMENT_ACCEPTED, self::AGREEMENT_DECLINED],
			true,
		);

		return $hasAgreementStatus ? $value : null;
	}

	private function isBelarusPortal(): bool
	{
		return PortalDetails::getPortalZone() === 'by';
	}
}
