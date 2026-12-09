<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Action\Add\Prepare;

use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Control\Handler\Exception\TemplateFieldValidateException;
use Bitrix\Tasks\V2\Internal\Entity\Template\TypeDictionary;
use CUser;

class PrepareResponsible implements PrepareFieldInterface
{
	public function __invoke(array $fields): array
	{
		$responsibles = $this->castResponsibleList($fields['RESPONSIBLES'] ?? null);
		$hasResponsibleList = $responsibles !== null;

		if ($hasResponsibleList)
		{
			$fields['RESPONSIBLES'] = $responsibles;
		}

		if (!$hasResponsibleList && !isset($fields['RESPONSIBLE_ID']))
		{
			throw new TemplateFieldValidateException(Loc::getMessage('TASKS_BAD_ASSIGNEE_ID'));
		}

		$isNewUserTemplate = (int)($fields['TPARAM_TYPE'] ?? null) === TypeDictionary::NEW_USERS;

		// an ordinary template needs a responsible, so a passed empty list is as invalid as no field at all
		if ($hasResponsibleList && $responsibles === [] && !$isNewUserTemplate)
		{
			throw new TemplateFieldValidateException(Loc::getMessage('TASKS_BAD_ASSIGNEE_ID'));
		}

		if (!isset($fields['RESPONSIBLE_ID']))
		{
			$fields['RESPONSIBLE_ID'] = (int)(array_values($fields['RESPONSIBLES'])[0] ?? 0);
		}

		if (!$isNewUserTemplate)
		{
			$r = CUser::GetByID($fields['RESPONSIBLE_ID']);
			if (!$r->Fetch())
			{
				throw new TemplateFieldValidateException(Loc::getMessage('TASKS_BAD_ASSIGNEE_EX'));
			}
		}

		if (!$hasResponsibleList)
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
