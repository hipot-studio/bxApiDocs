<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service;

use Bitrix\AiAssistant\Guard\ActiveAiAssistantGuard;
use Bitrix\AiAssistant\Guard\BitrixGptAgreementGuard;
use Bitrix\AiAssistant\Guard\IntranetGuard;
use Bitrix\AiAssistant\Guard\RegisterImBotMartaGuard;

class GuardService
{
	public function __construct(
		protected ActiveAiAssistantGuard $activeAiAssistantGuard,
		protected BitrixGptAgreementGuard $bitrixGptAgreementGuard,
		protected IntranetGuard $intranetGuard,
		protected RegisterImBotMartaGuard $registerImBotMartaGuard,
	)
	{
	}

	public function canUseMarta(?int $userId = null): bool
	{
		if (is_null($userId))
		{
			$userId = $this->getUserId();
		}

		return $this->activeAiAssistantGuard->hasAccess()
			&& $this->isAgreementAccepted()
			&& $this->intranetGuard->hasAccess($userId)
			&& $this->registerImBotMartaGuard->hasAccess();
	}

	public function isMartaAvailable(int $userId): bool
	{
		return $userId > 0
			&& $this->activeAiAssistantGuard->hasAccess()
			&& $this->intranetGuard->hasAccess($userId)
			&& $this->registerImBotMartaGuard->hasAccess();
	}

	public function isAgreementAccepted(): bool
	{
		return $this->bitrixGptAgreementGuard->hasAccess();
	}

	public function shouldShowMartaWidget(?int $userId = null): bool
	{
		if (is_null($userId))
		{
			$userId = $this->getUserId();
		}

		return $this->registerImBotMartaGuard->hasAccess() && $this->intranetGuard->hasAccess($userId);
	}

	protected function getUserId(): ?int
	{
		if (!empty($GLOBALS['USER']) && $GLOBALS['USER'] instanceof \CUser)
		{
			return (int)$GLOBALS['USER']->getId();
		}

		return null;
	}
}
