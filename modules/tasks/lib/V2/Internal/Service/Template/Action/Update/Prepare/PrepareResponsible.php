<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Prepare;

use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Control\Handler\Exception\TemplateFieldValidateException;
use CTaskTemplates;
use CUser;

class PrepareResponsible implements PrepareFieldInterface
{
	public function __invoke(array $fields, array $fullTemplateData): array
	{
		$responsibles = $this->castResponsibleList($fields['RESPONSIBLES'] ?? null);
		$hasResponsibleList = $responsibles !== null;
		$isNewUserTemplate = (int)$fullTemplateData['TPARAM_TYPE'] === CTaskTemplates::TYPE_FOR_NEW_USER;

		if (!$hasResponsibleList && !isset($fields['RESPONSIBLE_ID']))
		{
			return $fields;
		}

		if ($hasResponsibleList)
		{
			$fields['RESPONSIBLES'] = $responsibles;
		}

		// an ordinary template needs a responsible, so a passed empty list is as invalid as no field at all
		if ($hasResponsibleList && $responsibles === [] && !$isNewUserTemplate)
		{
			throw new TemplateFieldValidateException(Loc::getMessage('TASKS_BAD_ASSIGNEE_ID'));
		}

		// a passed list owns the whole role, so an empty one neither yields an id nor gets one back
		if (!isset($fields['RESPONSIBLE_ID']) && $responsibles !== [])
		{
			$fields['RESPONSIBLE_ID'] = (int)array_values($fields['RESPONSIBLES'])[0];
		}

		if (!$isNewUserTemplate && isset($fields['RESPONSIBLE_ID']))
		{
			$r = CUser::GetByID($fields['RESPONSIBLE_ID']);
			if (!$r->Fetch())
			{
				throw new TemplateFieldValidateException(Loc::getMessage('TASKS_BAD_ASSIGNEE_EX'));
			}
		}

		if (
			!$hasResponsibleList
			&& empty($fullTemplateData['RESPONSIBLES'])
		)
		{
			$fields['RESPONSIBLES'] = [$fields['RESPONSIBLE_ID']];
		}

		return $fields;
	}

	private function castResponsibleList(mixed $responsibles): ?array
	{
		if (is_string($responsibles))
		{
			$responsibles = unserialize($responsibles, ['allowed_classes' => false]);
		}

		return is_array($responsibles) ? array_values($responsibles) : null;
	}
}
