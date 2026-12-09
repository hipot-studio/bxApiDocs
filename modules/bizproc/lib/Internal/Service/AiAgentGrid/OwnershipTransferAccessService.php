<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid;

use Bitrix\Bizproc\Api\Enum\Template\CreateSource;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Access\AccessController;
use Bitrix\Bizproc\Internal\Access\Service\TemplateAuthorshipProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;

/**
 * Keeps the standard ACL semantics while evaluating authorship against this operation's fresh copy row.
 */
class OwnershipTransferAccessService extends TemplateAccessService
{
	public function __construct(private readonly array $copy)
	{
	}

	public function canTransfer(int $actorId): bool
	{
		$templateId = (int)($this->copy['ID'] ?? 0);
		if ($actorId <= 0 || $templateId <= 0)
		{
			return false;
		}

		try
		{
			$canEdit = $this->canEdit($templateId, $actorId);

			return $canEdit || (int)($this->copy['ACTIVATED_BY'] ?? 0) === $actorId;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function controller(?int $userId): AccessController
	{
		return new class((int)$userId, $this->copy) extends AccessController {
			public function __construct(int $userId, private readonly array $copy = [])
			{
				parent::__construct($userId);
			}

			protected function loadAuthorship(): TemplateAuthorshipProvider
			{
				return new class($this->copy) extends TemplateAuthorshipProvider {
					public function __construct(private readonly array $copy)
					{
					}

					public function isOwn(int $templateId, int $userId): bool
					{
						return $templateId > 0
							&& $userId > 0
							&& (int)($this->copy['ID'] ?? 0) === $templateId
							&& ($this->copy['TYPE'] ?? null) === WorkflowTemplateType::Nodes->value
							&& array_key_exists('SYSTEM_CODE', $this->copy)
							&& $this->copy['SYSTEM_CODE'] === null
							&& array_key_exists('CREATE_SOURCE', $this->copy)
							&& in_array($this->copy['CREATE_SOURCE'], [CreateSource::User->value, null], true)
							&& (int)($this->copy['CREATED_BY'] ?? 0) === $userId;
					}
				};
			}
		};
	}
}
