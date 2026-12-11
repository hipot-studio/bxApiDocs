<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Access;

use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Service\TemplateRightService;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\CheckList\Save;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Read;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Update;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateReadRepositoryInterface;

class TemplateAccessChecker
{
	public const RULE_READ = 'read';
	public const RULE_EDIT = 'edit';

	private const BATCH_LIMIT = 20;

	public function __construct(
		private readonly TemplateRightService $templateRightService,
		private readonly TemplateReadRepositoryInterface $templateReadRepository,
	)
	{
	}

	public function assertCanRead(int $templateId, Context $context): void
	{
		$this->assertExists($templateId);

		if (!(new Read())->check(new Template(id: $templateId), $context))
		{
			throw new AccessDeniedException();
		}
	}

	public function assertCanSave(int $templateId, Context $context): void
	{
		$this->assertExists($templateId);

		if (!(new Save())->check(new Template(id: $templateId), $context))
		{
			throw new AccessDeniedException();
		}
	}

	public function assertCanUpdate(int $templateId, Context $context): void
	{
		$this->assertExists($templateId);

		if (!(new Update())->check(new Template(id: $templateId), $context))
		{
			throw new AccessDeniedException();
		}
	}

	public function assertExists(int $templateId): void
	{
		if ($this->templateReadRepository->getActiveIds([$templateId]) === [])
		{
			throw new NotFoundException($templateId);
		}
	}

	/**
	 * @param self::RULE_* $rule
	 */
	public function assertBatch(array $templateIds, string $rule, int $userId): void
	{
		foreach ($templateIds as $templateId)
		{
			if (!is_int($templateId))
			{
				throw new InvalidRequestFieldTypeException('templateIds', 'integer');
			}
		}

		$templateIds = array_values(array_unique($templateIds));
		if ($templateIds === [])
		{
			throw new RequiredFieldInRequestException('templateIds');
		}

		if (count($templateIds) > self::BATCH_LIMIT)
		{
			throw new InvalidRequestFieldTypeException('templateIds', 'array');
		}

		$activeIds = array_flip($this->templateReadRepository->getActiveIds($templateIds));
		foreach ($templateIds as $templateId)
		{
			if (!isset($activeIds[$templateId]))
			{
				throw new NotFoundException($templateId);
			}
		}

		$rights = $this->templateRightService->getTemplateRightsBatch(
			userId: $userId,
			templateIds: $templateIds,
			rules: [$rule => ActionDictionary::TEMPLATE_ACTIONS[$rule]],
		);

		foreach ($templateIds as $templateId)
		{
			if (!($rights[$templateId][$rule] ?? false))
			{
				throw new AccessDeniedException();
			}
		}
	}
}
