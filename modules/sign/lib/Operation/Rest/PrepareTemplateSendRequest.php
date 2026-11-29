<?php

namespace Bitrix\Sign\Operation\Rest;

use Bitrix\Main;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item\Document\Template;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Result\Operation\Rest\TemplateSendRequestResult;
use Bitrix\Sign\Result\Result;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Integration\Rest\TemplateSendErrorCode;

/**
 * Resolves a request to send a company template by the caller, writing nothing.
 */
final class PrepareTemplateSendRequest implements Contract\Operation
{
	private readonly TemplateRepository $templateRepository;
	private readonly AccessControllerFactory $accessControllerFactory;
	/** @var \Closure(int): bool */
	private readonly \Closure $isActiveEmployee;
	/** @var \Closure(int): bool */
	private readonly \Closure $isActiveExtranetUser;

	/**
	 * @param \Closure(int): bool|null $isActiveEmployee an active member of the intranet
	 * @param \Closure(int): bool|null $isActiveExtranetUser an active account of the extranet outside the intranet
	 */
	public function __construct(
		private readonly string $templateUid,
		private readonly int $signerUserId,
		private readonly ?int $responsibleUserId,
		private readonly int $currentUserId,
		?TemplateRepository $templateRepository = null,
		?AccessControllerFactory $accessControllerFactory = null,
		?\Closure $isActiveEmployee = null,
		?\Closure $isActiveExtranetUser = null,
	)
	{
		$container = Container::instance();
		$this->templateRepository = $templateRepository ?? $container->getDocumentTemplateRepository();
		$this->accessControllerFactory = $accessControllerFactory ?? $container->getAccessControllerFactory();
		$this->isActiveEmployee = $isActiveEmployee ?? $this->isActivePortalEmployee(...);
		$this->isActiveExtranetUser = $isActiveExtranetUser ?? $this->isActivePortalExtranetUser(...);
	}

	public function launch(): Main\Result|TemplateSendRequestResult
	{
		$template = $this->findTemplateReadableByCurrentUser();
		if ($template === null)
		{
			return Result::createByErrorData(
				'Template not found.',
				TemplateSendErrorCode::TEMPLATE_NOT_FOUND->value,
			);
		}

		if (!$this->canBeSigner($this->signerUserId))
		{
			return Result::createByErrorData(
				'Signer not found.',
				TemplateSendErrorCode::SIGNER_NOT_FOUND->value,
			);
		}

		$responsibleUserId = $this->responsibleUserId ?? $this->currentUserId;
		if (!$this->canBeResponsible($responsibleUserId, $template))
		{
			return Result::createByErrorData(
				'Responsible user is not allowed.',
				TemplateSendErrorCode::RESPONSIBLE_NOT_ALLOWED->value,
			);
		}

		return new TemplateSendRequestResult($template, $this->signerUserId, $responsibleUserId);
	}

	/**
	 * A missing template and a template the caller may not send are indistinguishable,
	 * so the answer does not disclose templates beyond the caller's rights.
	 */
	private function findTemplateReadableByCurrentUser(): ?Template
	{
		$template = $this->templateRepository->getCompletedAndVisibleCompanyTemplateByUid($this->templateUid);
		if ($template === null || $template->hidden)
		{
			return null;
		}

		$accessController = $this->accessControllerFactory->createByUserId($this->currentUserId);
		if ($accessController?->checkByItem(ActionDictionary::ACTION_B2E_TEMPLATE_READ, $template) !== true)
		{
			return null;
		}

		return $template;
	}

	/**
	 * The HRM registers a candidate as an extranet account before the hire, so a signer is not bound to
	 * the intranet the way the responsible is.
	 */
	private function canBeSigner(int $userId): bool
	{
		return ($this->isActiveEmployee)($userId) || ($this->isActiveExtranetUser)($userId);
	}

	private function canBeResponsible(int $userId, Template $template): bool
	{
		if (!($this->isActiveEmployee)($userId))
		{
			return false;
		}

		$accessController = $this->accessControllerFactory->createByUserId($userId);

		return $accessController !== null
			&& $accessController->check(ActionDictionary::ACTION_B2E_DOCUMENT_ADD)
			&& $accessController->checkByItem(ActionDictionary::ACTION_B2E_TEMPLATE_READ, $template)
		;
	}

	private function isActivePortalEmployee(int $userId): bool
	{
		return $this->isActivePerson($userId)
			&& Config\User::instance()->canUserParticipateInSigning($userId)
		;
	}

	/**
	 * An account of the extranet outside the intranet: an administrator of the portal is often a member
	 * of the extranet group too, yet answers as an employee.
	 */
	private function isActivePortalExtranetUser(int $userId): bool
	{
		return $this->isActivePerson($userId)
			&& Main\Loader::includeModule('intranet')
			&& \Bitrix\Intranet\Util::isExtranetUser($userId)
			&& !Config\User::instance()->canUserParticipateInSigning($userId)
		;
	}

	/**
	 * Service accounts (Bitrix24.Network, e-mail, bots, the system account of REST) may sit in the extranet group
	 * or copy the departments of a user, so the kind of the account is checked against the list of the kernel.
	 * An empty EXTERNAL_AUTH_ID is not required: an employee signed in through LDAP carries a mark there too.
	 */
	private function isActivePerson(int $userId): bool
	{
		$row = Main\UserTable::query()
			->setSelect(['ID'])
			->where('ID', $userId)
			->where('ACTIVE', true)
			->where('REAL_USER', 'expr', true)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}
}
