<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Integration\Sender\Service;

use Bitrix\Bizproc\Integration\Sender\EmailTemplateBuilder;
use Bitrix\Bizproc\Integration\Sender\EmailTemplateRepository;
use Bitrix\Bizproc\Public\Integration\Sender\Dto\EmailTemplateSelectorSettingsDto;

class EmailTemplateService
{
	private const EDIT_URL_TEMPLATE = '/marketing/template/edit/#id#/';
	private const CREATE_URL = '/marketing/template/edit/0/';

	private EmailTemplateRepository $repository;

	public function __construct()
	{
		$this->repository = new EmailTemplateRepository();
	}

	public function isAvailable(): bool
	{
		return $this->repository->isAvailable();
	}

	public function isUsable(int $templateId): bool
	{
		return $this->repository->isUsable($templateId);
	}

	public function canView(int $userId): bool
	{
		return $this->repository->canView($userId);
	}

	public function canModify(int $userId): bool
	{
		return $this->repository->canModify($userId);
	}

	public function getSelectorSettings(int $userId): EmailTemplateSelectorSettingsDto
	{
		$canModify = $this->canModify($userId);

		return new EmailTemplateSelectorSettingsDto(
			entityId: EmailTemplateRepository::SELECTOR_ENTITY_ID,
			editUrlTemplate: $canModify ? self::EDIT_URL_TEMPLATE : null,
			createUrl: $canModify ? self::CREATE_URL : null,
		);
	}

	public function buildLetter(int $templateId, string $htmlText, string $signatureHtml): ?string
	{
		$content = $this->repository->getUsableContent($templateId);
		if ($content === null)
		{
			return null;
		}

		return (new EmailTemplateBuilder())->build($content, $htmlText, $signatureHtml);
	}
}
