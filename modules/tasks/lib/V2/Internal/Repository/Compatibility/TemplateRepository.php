<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Compatibility;

use Bitrix\Tasks\Control\Exception\TemplateNotFoundException;
use CTaskTemplates;

class TemplateRepository
{
	public function getTemplateData(int $templateId): array
	{
		$template = CTaskTemplates::GetByID($templateId)->Fetch();

		return $this->prepareTemplateData($template);
	}

	public function getRecyclebinTemplateData(int $templateId): array
	{
		$template = CTaskTemplates::GetList([], [
			'ID' => $templateId,
			'ZOMBIE' => 'Y',
		])->Fetch();

		return $this->prepareTemplateData($template);
	}

	private function prepareTemplateData(array|false $template): array
	{

		if (empty($template))
		{
			throw new TemplateNotFoundException();
		}

		$template['ID'] = (int)$template['ID'];

		return $template;
	}
}
