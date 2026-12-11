<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\RequisitePreset;

use Bitrix\Crm\V2\Public\Command\RequisitePreset\ChangeCurrentCountryCommand;
use Bitrix\Crm\V2\Public\Command\RequisitePreset\SaveCommand;
use Bitrix\Crm\V2\Public\Command\RequisitePreset\SetDefaultCommand;
use Bitrix\Crm\V2\Public\Provider\RequisitePreset\PresetProvider;
use Bitrix\Crm\Service\Container;
use Bitrix\Main;

Main\Localization\Loc::loadMessages(__FILE__);

final class Editor extends Main\Engine\Controller
{
	public function configureActions(): array
	{
		$filters = [
			new Main\Engine\ActionFilter\Authentication(),
			new Main\Engine\ActionFilter\HttpMethod([Main\Engine\ActionFilter\HttpMethod::METHOD_POST]),
			new Main\Engine\ActionFilter\Csrf(),
		];

		return [
			'get' => ['prefilters' => $filters],
			'create' => ['prefilters' => $filters],
			'update' => ['prefilters' => $filters],
			'setDefault' => ['prefilters' => $filters],
			'changeCurrentCountry' => ['prefilters' => $filters],
		];
	}

	public function getAction($id = null): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}
		$parsed = null;
		$hasId = func_num_args() > 0;
		if ($this->getSourceParametersList() !== null)
		{
			$hasId = false;
			foreach ($this->getSourceParametersList() as $source)
			{
				if ((is_array($source) && array_key_exists('id', $source))
					|| ($source instanceof \ArrayAccess && $source->offsetExists('id')))
				{
					$hasId = true;
					break;
				}
			}
		}
		if ($hasId && !$this->parseId($id, $parsed))
		{
			return $this->invalid('ID');
		}

		return $this->respond((new PresetProvider($this->actorId()))->getEditorData($parsed));
	}

	public function createAction($fields = null, $source = null, $sampleId = null): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}
		if (!is_array($fields) || !is_string($source))
		{
			return $this->invalid('FIELDS');
		}
		$parsedSample = null;
		if ($sampleId !== null && !$this->parseId($sampleId, $parsedSample, true))
		{
			return $this->invalid('SAMPLE_ID');
		}

		return $this->respond((new SaveCommand($this->actorId(), null, $fields, $source, $parsedSample))->run());
	}

	public function updateAction($id = null, $fields = null): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}
		$parsed = null;
		if (!$this->parseId($id, $parsed) || !is_array($fields))
		{
			return $this->invalid(!is_array($fields) ? 'FIELDS' : 'ID');
		}

		return $this->respond((new SaveCommand($this->actorId(), $parsed, $fields))->run());
	}

	public function setDefaultAction($id = null, $ownerType = null): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}
		$parsed = null;
		if (!$this->parseId($id, $parsed) || !is_string($ownerType))
		{
			return $this->invalid(!is_string($ownerType) ? 'OWNER_TYPE' : 'ID');
		}

		return $this->respond((new SetDefaultCommand($this->actorId(), $parsed, $ownerType))->run());
	}

	public function changeCurrentCountryAction($change = null): ?array
	{
		if (!$this->checkAccess())
		{
			return null;
		}
		if ($change !== 0 && $change !== 1 && $change !== '0' && $change !== '1')
		{
			return $this->invalid('CHANGE');
		}

		return $this->respond((new ChangeCurrentCountryCommand($this->actorId(), (int)$change))->run());
	}

	private function actorId(): int
	{
		return (int)Container::getInstance()->getContext()->getUserId();
	}

	private function checkAccess(): bool
	{
		$userId = $this->actorId();
		if ($userId > 0 && Container::getInstance()->getUserPermissions($userId)->isCrmAdmin())
		{
			return true;
		}
		$this->addError(new Main\Error(
			(string)Main\Localization\Loc::getMessage('CRM_REQUISITE_PRESET_EDITOR_ACCESS_DENIED'),
			'ACCESS_DENIED',
		));

		return false;
	}

	private function parseId(mixed $value, ?int &$parsed, bool $allowZero = false): bool
	{
		if (is_int($value))
		{
			$parsed = $value;
		}
		elseif (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1)
		{
			$digits = ltrim($value, '0');
			if (strlen($digits) > 10 || (strlen($digits) === 10 && strcmp($digits, '2147483647') > 0))
			{
				return false;
			}
			$parsed = $digits === '' ? 0 : (int)$digits;
		}
		else
		{
			return false;
		}

		return ($allowZero || $parsed > 0) && $parsed <= 2147483647;
	}

	private function invalid(string $field): ?array
	{
		$customData = in_array($field, ['NAME', 'ACTIVE', 'SORT', 'ID', 'SAMPLE_ID'], true)
			? ['field' => $field]
			: null;
		$this->addError(new Main\Error(
			(string)Main\Localization\Loc::getMessage('CRM_REQUISITE_PRESET_EDITOR_INVALID_ARGUMENT'),
			'INVALID_ARGUMENT',
			$customData,
		));

		return null;
	}

	private function respond(Main\Result $result): ?array
	{
		if ($result->isSuccess())
		{
			return $result->getData();
		}
		foreach ($result->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			$key = 'CRM_REQUISITE_PRESET_EDITOR_' . $code;
			$message = Main\Localization\Loc::getMessage($key)
				?? Main\Localization\Loc::getMessage('CRM_REQUISITE_PRESET_EDITOR_PRESET_OPERATION_FAILED');
			$this->addError(new Main\Error((string)$message, $code, $error->getCustomData()));
		}

		return null;
	}
}
